<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use Wikimedia\Rdbms\IDatabase;
use MediaWiki\Permissions\Authority;

/** Order lifecycle shared by the wiki owner UI and the authenticated assistant. */
final class OrderControl {
	private OrderReviewStore $reviews;

	public function __construct( private readonly IDatabase $db ) {
		$this->reviews = new OrderReviewStore( $db );
	}

	public static function terminal( string $state ): bool {
		return in_array( $state, [ 'closed', 'stopped' ], true );
	}

	/** A rejected plan or annotated draft can be revised before any write was attempted. */
	public static function canRevise( object $order, ?object $review ): bool {
		if ( (int)$order->uaio_next !== 0 || json_decode( $order->uaio_results, true ) !== [] ||
			$review === null || $review->uaior_feedback === '' ) {
			return false;
		}
		return ( $order->uaio_state === 'stopped' && $review->uaior_status === 'stopped' &&
			$review->uaior_decision === 'changes' && in_array( $review->uaior_phase, [ 'draft', 'fields' ], true ) ) ||
			( $order->uaio_state === 'research' && $review->uaior_phase === 'draft' &&
				$review->uaior_status === 'approved' );
	}

	/** Pure projection: no side effects on a logbook GET. */
	public static function effectiveState( object $order, ?object $review, int $now ): string {
		$state = $order->uaio_state;
		if ( !in_array( $state, [ 'draft', 'research', 'approval', 'ready', 'halted', 'report' ], true ) ) {
			return $state;
		}
		$status = $review->uaior_status ?? 'missing';
		if ( $state === 'report' ) {
			return $status === 'approved' ? 'closed' :
				( in_array( $status, [ 'stopped', 'missing', 'closed' ], true ) ? 'stopped' : 'report' );
		}
		if ( in_array( $status, [ 'stopped', 'missing', 'closed' ], true ) ||
			( $status === 'pending' && (int)$review->uaior_expires <= $now ) ) {
			return 'stopped';
		}
		if ( $status === 'approved' ) {
			return [ 'draft' => 'research', 'approval' => 'ready' ][$state] ?? $state;
		}
		// If approval unexpectedly became pending, do not report a ready order.
		return [ 'research' => 'draft', 'ready' => 'approval' ][$state] ?? $state;
	}

	public function row( int $owner, int $actor, int $id ): ?object {
		return $this->db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order' )->where( [
			'uaio_owner' => $owner, 'uaio_actor' => $actor, 'uaio_id' => $id,
		] )->caller( __METHOD__ )->fetchRow() ?: null;
	}

	public function rowForTask( string $task ): ?object {
		return $this->db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order' )->where( [
			'uaio_task' => $task,
		] )->caller( __METHOD__ )->fetchRow() ?: null;
	}

	public function globalRow( int $id ): ?object {
		return $this->db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order' )
			->where( [ 'uaio_id' => $id ] )->caller( __METHOD__ )->fetchRow() ?: null;
	}
	public function taskAccount( string $task ): ?object {
		return $this->db->newSelectQueryBuilder()->select( [ 'uaior_owner', 'uaior_actor' ] )
			->from( 'uai_order_review' )->where( [ 'uaior_task' => $task ] )
			->orderBy( [ 'uaior_created', 'uaior_id' ] )->limit( 1 )->caller( __METHOD__ )->fetchRow() ?: null;
	}

	/** Historical reviews without a new order row cannot prove that all edits completed. */
	public static function legacyState( array $rows, int $now ): string {
		foreach ( $rows as $review ) {
			if ( $review->uaior_phase === 'report' && $review->uaior_status === 'approved' ) {
				return 'confirmed';
			}
		}
		foreach ( $rows as $review ) {
			if ( ( $review->uaior_status === 'pending' &&
				( $review->uaior_phase === 'report' || (int)$review->uaior_expires > $now ) ) ||
				( $review->uaior_status === 'approved' && $review->uaior_phase !== 'report' ) ) {
				return 'legacy-open';
			}
		}
		return 'legacy-ended';
	}

	/** Older orders have reviews but no 0.5 engine row. Pending reviews (even
	 * expired ones) and non-report approvals can be closed by the wiki owner. */
	public static function legacyHasOpenReviews( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( $row->uaior_status === 'pending' ||
				( $row->uaior_status === 'approved' && $row->uaior_phase !== 'report' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Revoke legacy permissions without deleting decisions or inventing a report. */
	public function closeLegacy( int $owner, int $actor, string $task, ?int $performer = null ): bool {
		if ( $task === '' || strlen( $task ) > 120 ) {
			return false;
		}
		return $this->reviews->withOrderLock( function () use ( $owner, $actor, $task, $performer ): bool {
			// Never bypass the engine's stop and uncertain-write safeguards.
			if ( $this->rowForTask( $task ) ) {
				return false;
			}
			$rows = iterator_to_array( $this->db->newSelectQueryBuilder()->select( '*' )
				->from( 'uai_order_review' )->where( [
					'uaior_owner' => $owner, 'uaior_actor' => $actor, 'uaior_task' => $task,
				] )->forUpdate()->caller( __METHOD__ )->fetchResultSet(), false );
			if ( !$rows ) {
				return false;
			}
			if ( !self::legacyHasOpenReviews( $rows ) ) { return true; }
			foreach ( $rows as $review ) {
				if ( $review->uaior_phase === 'report' && $review->uaior_status === 'pending' ) {
					$this->reviews->stop( $review );
				}
			}
			$this->reviews->closeOrder( $owner, $actor, $task );
			$this->clearProgress( (object)[ 'uaio_owner' => $owner, 'uaio_actor' => $actor, 'uaio_task' => $task ] );
			OrderEvents::record( $this->db, $task, $performer, 'close-legacy' );
			return true;
		} );
	}

	/** Filing is independent of the order state. Only definitively ended orders
	 * and eligible historical orders can be filed; stopped orders remain resumable.
	 * The same predicate is used by the logbook and the POST handler. */
	public static function canArchive( ?object $order, array $rows, int $now, ?object $review = null ): bool {
		if ( self::legacyHasOpenReviews( $rows ) ) {
			return false;
		}
		if ( $order ) {
			return self::effectiveState( $order, $review, $now ) === 'closed';
		}
		// Legacy reviews predate the optional creation timestamp. A recorded draft
		// and absence of open reviews suffice; never invent a timestamp.
		foreach ( $rows as $row ) {
			if ( $row->uaior_phase === 'draft' ) {
				return true;
			}
		}
		return false;
	}

	/** Reversible filing by globally unique task, not by the current executor.
	 * Caller has already checked the central logbook management permission. */
	public function archiveTask( string $task, bool $archive, int $performer ): bool {
		if ( $task === '' || strlen( $task ) > 120 ) {
			return false;
		}
		return $this->reviews->withOrderLock( function () use ( $task, $archive, $performer ): bool {
			$rows = iterator_to_array( $this->db->newSelectQueryBuilder()->select( '*' )
				->from( 'uai_order_review' )->where( [ 'uaior_task' => $task ] )
				->orderBy( [ 'uaior_created', 'uaior_id' ] )->forUpdate()->caller( __METHOD__ )->fetchResultSet(), false );
			if ( !$rows ) { return false; }
			$identity = [ 'uaia_task' => $task ];
			if ( !$archive ) {
				// Restore existing archives regardless of executor changes or old storage pair.
				$this->db->newDeleteQueryBuilder()->deleteFrom( 'uai_order_archive' )
					->where( $identity )->caller( __METHOD__ )->execute();
				if ( $this->db->affectedRows() ) { OrderEvents::record( $this->db, $task, $performer, 'restore' ); }
				return true;
			}
			$order = $this->rowForTask( $task );
			$review = $order ? $this->reviews->find( $order->uaio_review, true ) : null;
			if ( !self::canArchive( $order, $rows, time(), $review ) ) { return false; }
			if ( $this->db->newSelectQueryBuilder()->select( 'uaia_task' )->from( 'uai_order_archive' )
				->where( $identity )->forUpdate()->caller( __METHOD__ )->fetchField() !== false ) {
				return true;
			}
			// Stable original participants, even after a takeover by another executor.
			$participants = OrderParticipants::ids( $order, $rows[0] );
			$this->db->newInsertQueryBuilder()->insertInto( 'uai_order_archive' )->ignore()
				->row( $identity + [ 'uaia_owner' => $participants['requesterId'], 'uaia_actor' => $participants['assigneeId'],
					'uaia_archived' => time() ] )->caller( __METHOD__ )->execute();
			if ( $this->db->affectedRows() ) { OrderEvents::record( $this->db, $task, $performer, 'archive' ); }
			return true;
		} );
	}

	public static function canResume( object $row ): bool {
		$results = json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR );
		return in_array( $row->uaio_state, [ 'stopped', 'halted' ], true ) &&
			( $row->uaio_state !== 'halted' || $results !== [] ) && count( $results ) === (int)$row->uaio_next &&
			!array_filter( $results, static fn ( $r ) => !OrderOutcome::continuable( $r ) );
	}

	public function resume( int $id, int $owner, int $actor, int $performer, ?Authority $authority = null ): object {
		return $this->reviews->withOrderLock( function () use ( $id, $owner, $actor, $performer, $authority ) {
			$row = $this->globalRow( $id );
			if ( $row ) { $row = $this->syncLocked( $row ); }
			if ( !$row || !self::canResume( $row ) ) {
				throw new \RuntimeException( 'Only stopped or halted orders with durable, safely consumed prior outcomes can resume.' );
			}
			$active = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order' )
				->where( [ 'uaio_actor' => $actor, 'uaio_owner' => $owner ] )
				->andWhere( $this->db->expr( 'uaio_id', '!=', $id ) )
				->andWhere( $this->db->expr( 'uaio_state', '!=', 'closed' ) )
				->andWhere( $this->db->expr( 'uaio_state', '!=', 'stopped' ) )
				->forUpdate()->caller( __METHOD__ )->fetchResultSet();
			foreach ( $active as $other ) {
				if ( !self::terminal( $this->syncLocked( $other )->uaio_state ) ) {
					throw new \RuntimeException( 'The current executor already has an active order.' );
				}
			}
			$plan = json_decode( $row->uaio_plan, true, 512, JSON_THROW_ON_ERROR );
			$results = json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR );
			if ( isset( $plan[0]['rplPlan'] ) && ( $actor !== (int)$row->uaio_actor || $owner !== (int)$row->uaio_owner ) ) {
				throw new \RuntimeException( 'A reserved RPL section must resume with the original authenticated accounts; close it first to release the remaining plan.' );
			}
			if ( $authority !== null ) {
				$results = RefreshPageLinks::reconcile( $results, $authority );
			}
			$next = (int)$row->uaio_next;
			if ( $next > count( $plan ) ) { throw new \RuntimeException( 'Invalid checkpoint.' ); }
			$phase = !$plan ? 'draft' : ( $next === count( $plan ) ? 'report' : 'fields' );
			$text = $phase === 'draft' ? $row->uaio_draft : ( $phase === 'report' ?
				OrderLimits::report( $results ) : $row->uaio_plan );
			$this->reviews->closeOrder( (int)$row->uaio_owner, (int)$row->uaio_actor, $row->uaio_task );
			$b = random_bytes( 16 );
			$b[6] = chr( ( ord( $b[6] ) & 15 ) | 64 );
			$b[8] = chr( ( ord( $b[8] ) & 63 ) | 128 );
			$review = vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
			$r = $this->reviews->create( $review, $owner, $actor, $row->uaio_task, $phase, $text );
			if ( !$r || isset( $r->blockingReview ) ) {
				throw new \RuntimeException( 'A review is already active.' );
			}
			$state = [ 'draft' => 'draft', 'fields' => 'approval', 'report' => 'report' ][$phase];
			$this->db->newUpdateQueryBuilder()->update( 'uai_order' )->set( [
				'uaio_owner' => $owner, 'uaio_actor' => $actor, 'uaio_state' => $state,
				'uaio_review' => $review, 'uaio_updated' => time(),
				'uaio_results' => json_encode( $results, JSON_THROW_ON_ERROR ),
			] )->where( [ 'uaio_id' => $id ] )->caller( __METHOD__ )->execute();
			OrderEvents::record( $this->db, $row->uaio_task, $performer, 'resume' );
			return $this->globalRow( $id );
		} );
	}

	/** Caller holds the same account lock as the write-claim path. */
	public function syncLocked( object $row ): object {
		$review = $this->reviews->find( $row->uaio_review, true, true );
		$state = self::effectiveState( $row, $review, time() );
		if ( $state !== $row->uaio_state ) {
			if ( $state === 'closed' ) { RplIntegration::releaseClosed( $row ); }
			if ( self::terminal( $state ) ) {
				$this->reviews->closeOrder( (int)$row->uaio_owner, (int)$row->uaio_actor, $row->uaio_task );
				$this->clearProgress( $row );
			}
			$this->setState( $row, $state );
			$row->uaio_state = $state;
		}
		return $row;
	}

	private function setState( object $row, string $state ): void {
		$this->db->newUpdateQueryBuilder()->update( 'uai_order' )->set( [
			'uaio_state' => $state, 'uaio_updated' => time(),
		] )->where( [
			'uaio_owner' => (int)$row->uaio_owner, 'uaio_actor' => (int)$row->uaio_actor,
			'uaio_id' => (int)$row->uaio_id,
		] )->caller( __METHOD__ )->execute();
	}

	private function clearProgress( object $row ): void {
		// Never clear another order's banner.
		$this->db->newDeleteQueryBuilder()->deleteFrom( 'uai_progress' )->where( [
			'uaip_owner' => (int)$row->uaio_owner, 'uaip_actor' => (int)$row->uaio_actor, 'uaip_task' => $row->uaio_task,
		] )->caller( __METHOD__ )->execute();
	}

	/** Permanent ending is distinct from a pause and from a confirmed report. */
	public static function canClose( object $row ): bool {
		return $row->uaio_state === 'stopped';
	}

	public function close( int $id, int $performer ): bool {
		return $this->reviews->withOrderLock( function () use ( $id, $performer ): bool {
			$row = $this->globalRow( $id );
			if ( !$row ) { return false; }
			$row = $this->syncLocked( $row );
			if ( $row->uaio_state === 'closed' ) { return true; }
			// Never convert an active or unresolved claim into an ended order.
			if ( !self::canClose( $row ) ) { return false; }
			$review = $this->reviews->find( $row->uaio_review, true );
			if ( $review && $review->uaior_status === 'pending' ) {
				$this->reviews->stop( $review );
			}
			$this->reviews->closeOrder( (int)$row->uaio_owner, (int)$row->uaio_actor, $row->uaio_task );
			RplIntegration::releaseClosed( $row );
			$this->setState( $row, 'closed' );
			$this->clearProgress( $row );
			OrderEvents::record( $this->db, $row->uaio_task, $performer, 'close' );
			return true;
		} );
	}

	/** Stop only under an account lock; approvals and execution share this lock. */
	public function stop( int $owner, int $actor, int $id, ?int $performer = null ): ?object {
		return $this->reviews->withOrderLock( function () use ( $owner, $actor, $id, $performer ) {
			$row = $this->row( $owner, $actor, $id );
			if ( !$row ) { return null; }
			$row = $this->syncLocked( $row );
			if ( self::terminal( $row->uaio_state ) ) { return $row; }
			if ( $row->uaio_state === 'stop-requested' ) { return $row; }
			$review = $this->reviews->find( $row->uaio_review, true );
			// A pending completion review is deferred, never falsely acknowledged.
			if ( $review ) { $this->reviews->stop( $review ); }
			$this->reviews->closeOrder( $owner, $actor, $row->uaio_task );
			$state = $row->uaio_state === 'executing' ? 'stop-requested' : 'stopped';
			$this->setState( $row, $state );
			OrderEvents::record( $this->db, $row->uaio_task, $performer, 'stop' );
			$this->clearProgress( $row );
			$row->uaio_state = $state;
			return $row;
		} );
	}
}
