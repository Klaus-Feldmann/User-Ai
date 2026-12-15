<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use Wikimedia\Rdbms\IDatabase;

final class OrderReviewStore {
	public const PHASES = [ 'draft', 'fields', 'report' ];
	private const REQUEST_LIFETIME = 1800;

	public function __construct( private readonly IDatabase $db ) {
	}

	public static function validId( string $id ): bool {
		return (bool)preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id );
	}

	public function create( string $id, int $owner, int $actor, string $task, string $phase, string $text ): ?object {
		return $this->withAccountLock( $actor,
			fn () => $this->createLocked( $id, $owner, $actor, $task, $phase, $text ) );
	}

	public function withAccountLock( int $actor, callable $work ): mixed {
		return $this->db->doAtomicSection( __METHOD__, function () use ( $actor, $work ) {
			// Different MCP installations share this account's counter row in the wiki.
			$this->db->newInsertQueryBuilder()->insertInto( 'uai_order_counter' )->ignore()
				->row( [ 'uaioc_actor' => $actor, 'uaioc_number' => 0 ] )->caller( __METHOD__ )->execute();
			$this->db->newSelectQueryBuilder()->select( 'uaioc_number' )->from( 'uai_order_counter' )
				->where( [ 'uaioc_actor' => $actor ] )->forUpdate()->caller( __METHOD__ )->fetchField();
			return $work();
		} );
	}

	private function createLocked( string $id, int $owner, int $actor, string $task, string $phase, string $text ): ?object {
		$now = time();
		$this->db->newDeleteQueryBuilder()->deleteFrom( 'uai_order_review' )
			->where( $this->db->expr( 'uaior_expires', '<=', $now ) )
			->andWhere( [
				'uaior_owner' => $owner, 'uaior_actor' => $actor,
				'uaior_status' => 'pending', 'uaior_phase' => [ 'draft', 'fields' ], 'uaior_created' => null,
			] )->caller( __METHOD__ )->execute();

		$existing = $this->find( $id );
		if ( !$existing ) {
			$blocking = $this->blockingReview( $owner, $actor, $task, $phase );
			if ( $blocking ) {
				return (object)[ 'blockingReview' => $blocking ];
			}
		}

		$this->db->newInsertQueryBuilder()->insertInto( 'uai_order_review' )->ignore()->row( [
			'uaior_id' => $id,
			'uaior_owner' => $owner,
			'uaior_actor' => $actor,
			'uaior_task' => $task,
			'uaior_phase' => $phase,
			'uaior_text' => $text,
			'uaior_status' => 'pending',
			'uaior_feedback' => '',
			'uaior_expires' => $now + self::REQUEST_LIFETIME,
			'uaior_created' => $now,
		] )->caller( __METHOD__ )->execute();
		$row = $this->find( $id );
		return $row && (int)$row->uaior_owner === $owner && (int)$row->uaior_actor === $actor &&
			$row->uaior_task === $task && $row->uaior_phase === $phase && $row->uaior_text === $text
			? $row : null;
	}

	/** Must be called under the account lock. A null phase checks progress updates. */
	public function blockingReview( int $owner, int $actor, string $task, ?string $phase = null ): ?object {
		$account = [ 'uaior_owner' => $owner, 'uaior_actor' => $actor ];
		$conditions = $account + [ 'uaior_status' => 'pending' ];
		if ( $phase === null ) {
			$conditions[] = $this->db->expr( 'uaior_task', '!=', $task );
		}
		$pending = $this->selectBlockingReview( $conditions + [ 'uaior_phase' => 'report' ] ) ??
			$this->selectBlockingReview( [
				...$conditions, 'uaior_phase' => [ 'draft', 'fields' ],
				$this->db->expr( 'uaior_expires', '>', time() ),
			] );
		if ( $pending ) {
			return $pending;
		}

		$approved = $account + [ 'uaior_status' => 'approved', 'uaior_phase' => 'draft' ];
		if ( $phase !== 'draft' ) {
			$approved[] = $this->db->expr( 'uaior_task', '!=', $task );
		}
		return $this->selectBlockingReview( $approved );
	}

	private function selectBlockingReview( array $conditions ): ?object {
		return $this->db->newSelectQueryBuilder()->select( [ 'uaior_task', 'uaior_id' ] )->from( 'uai_order_review' )
			->where( $conditions )->orderBy( [ 'uaior_expires', 'uaior_id' ], 'DESC' )->limit( 1 )
			->forUpdate()->caller( __METHOD__ )->fetchRow() ?: null;
	}

	public function find( string $id, bool $includeExpired = false ): ?object {
		if ( !self::validId( $id ) ) {
			return null;
		}
		$row = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order_review' )
			->where( [ 'uaior_id' => $id ] )->caller( __METHOD__ )->fetchRow();
		if ( !$row || ( !$includeExpired && $row->uaior_status === 'pending' && $row->uaior_phase !== 'report' &&
			(int)$row->uaior_expires <= time() ) ) {
			return null;
		}
		return $row;
	}

	public function hasConfirmedReport( int $owner, int $actor, string $task ): bool {
		return (bool)$this->db->newSelectQueryBuilder()->select( 'uaior_id' )->from( 'uai_order_review' )
			->where( [ 'uaior_owner' => $owner, 'uaior_actor' => $actor, 'uaior_task' => $task,
				'uaior_phase' => 'report', 'uaior_status' => 'approved' ] )->caller( __METHOD__ )->fetchRow();
	}

	/** List orders recorded since the log was introduced, including the decisions of each phase. */
	public function logPage( int $owner, int $actor, int $offset, int $limit ): array {
		$account = [ 'uaior_owner' => $owner, 'uaior_actor' => $actor,
			$this->db->expr( 'uaior_created', '>', 0 ) ];
		$results = $this->db->newSelectQueryBuilder()->select( [ 'uaior_task', 'started' => 'MIN(uaior_created)' ] )
			->from( 'uai_order_review' )->where( $account + [ 'uaior_phase' => 'draft' ] )->groupBy( 'uaior_task' )
			->orderBy( [ 'started', 'uaior_task' ], 'DESC' )->offset( $offset )->limit( $limit + 1 )
			->caller( __METHOD__ )->fetchResultSet();
		$tasks = [];
		foreach ( $results as $result ) {
			$tasks[] = $result->uaior_task;
		}
		$more = count( $tasks ) > $limit;
		$orders = array_fill_keys( array_slice( $tasks, 0, $limit ), [] );
		if ( $orders ) {
			$rows = $this->db->newSelectQueryBuilder()->select( [ 'uaior_id', 'uaior_task', 'uaior_phase',
				'uaior_status', 'uaior_created', 'uaior_decided', 'uaior_decision', 'uaior_expires' ] )->from( 'uai_order_review' )
				->where( $account + [ 'uaior_task' => array_keys( $orders ) ] )
				->orderBy( [ 'uaior_created', 'uaior_expires', 'uaior_id' ], 'ASC' )->caller( __METHOD__ )->fetchResultSet();
			foreach ( $rows as $row ) {
				$orders[$row->uaior_task][] = $row;
			}
		}
		return [ $orders, $more ];
	}

	public function pending( int $owner, int $actor, ?string $task = null ): ?object {
		return $this->db->newSelectQueryBuilder()->select( [ 'uaior_id', 'uaior_task', 'uaior_status', 'uaior_phase' ] )
			->from( 'uai_order_review' )
			->where( [
				'uaior_owner' => $owner,
				'uaior_actor' => $actor,
				'uaior_status' => 'pending',
				...( $task === null ? [] : [ 'uaior_task' => $task ] ),
				$this->db->orExpr( [ 'uaior_phase' => 'report', $this->db->expr( 'uaior_expires', '>', time() ) ] ),
			] )->orderBy( [ 'uaior_expires', 'uaior_id' ], 'DESC' )->limit( 1 )
			->caller( __METHOD__ )->fetchRow() ?: null;
	}

	public function active( int $owner, int $actor, string $task ): ?object {
		return $this->db->newSelectQueryBuilder()->select( [ 'uaior_id', 'uaior_task', 'uaior_status' ] )
			->from( 'uai_order_review' )->where( [
				'uaior_owner' => $owner,
				'uaior_actor' => $actor,
				'uaior_task' => $task,
				'uaior_status' => 'approved',
			'uaior_phase' => 'draft',
			] )->orderBy( [ 'uaior_expires', 'uaior_id' ], 'DESC' )->limit( 1 )
			->caller( __METHOD__ )->fetchRow() ?: null;
	}

	public function stop( object $row ): bool {
		$conditions = [
			'uaior_id' => $row->uaior_id,
			'uaior_owner' => $row->uaior_owner,
			'uaior_actor' => $row->uaior_actor,
			'uaior_status' => $row->uaior_status,
		];
		if ( $row->uaior_status === 'pending' ) {
			if ( $row->uaior_phase !== 'report' ) {
				$conditions[] = $this->db->expr( 'uaior_expires', '>', time() );
			}
		} elseif ( $row->uaior_status !== 'approved' || $row->uaior_phase === 'report' ) {
			return false;
		}
		$this->db->newUpdateQueryBuilder()->update( 'uai_order_review' )
			->set( [ 'uaior_status' => 'stopped' ] + ( $row->uaior_status === 'pending' ?
				[ 'uaior_decision' => 'stopped', 'uaior_decided' => time() ] : [] ) )->where( $conditions )->caller( __METHOD__ )->execute();
		return $this->db->affectedRows() === 1;
	}

	public function closeOrder( int $owner, int $actor, string $task ): void {
		$this->db->newUpdateQueryBuilder()->update( 'uai_order_review' )
			->set( [ 'uaior_status' => 'closed' ] )->where( [
				'uaior_owner' => $owner,
				'uaior_actor' => $actor,
				'uaior_task' => $task,
				'uaior_phase' => [ 'draft', 'fields' ],
				'uaior_status' => [ 'pending', 'approved' ],
			] )->caller( __METHOD__ )->execute();
	}

	public function decide( object $row, string $decision, string $feedback ): bool {
		if ( !in_array( $decision, [ 'approved', 'stopped' ], true ) || strlen( $feedback ) > 4000 ) {
			return false;
		}
		if ( $row->uaior_phase === 'report' && $decision === 'approved' && $feedback === '' ) {
			return $this->withAccountLock( (int)$row->uaior_actor, function () use ( $row ): bool {
				if ( !$this->saveDecision( $row, 'approved', '' ) ) {
					return false;
				}
				$this->db->newDeleteQueryBuilder()->deleteFrom( 'uai_progress' )->where( [
					'uaip_owner' => $row->uaior_owner, 'uaip_actor' => $row->uaior_actor,
					'uaip_task' => $row->uaior_task, 'uaip_status' => 'completed',
				] )->caller( __METHOD__ )->execute();
				return true;
			} );
		}
		return $this->saveDecision( $row, $decision, $feedback );
	}

	private function saveDecision( object $row, string $decision, string $feedback ): bool {
		$status = $feedback === '' ? $decision : 'stopped';
		$this->db->newUpdateQueryBuilder()->update( 'uai_order_review' )
			->set( [ 'uaior_status' => $status, 'uaior_feedback' => $feedback,
				'uaior_decision' => $feedback === '' ? $status : 'changes', 'uaior_decided' => time() ] )
			->where( [
				'uaior_id' => $row->uaior_id,
				'uaior_owner' => $row->uaior_owner,
				'uaior_actor' => $row->uaior_actor,
				'uaior_status' => 'pending',
				...( $row->uaior_phase === 'report' ? [] : [ $this->db->expr( 'uaior_expires', '>', time() ) ] ),
			] )->caller( __METHOD__ )->execute();
		return $this->db->affectedRows() === 1;
	}
}
