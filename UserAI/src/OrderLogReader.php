<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use Wikimedia\Rdbms\IDatabase;
use MediaWiki\Permissions\Authority;

/** One read-only projection of the logbook, shared by browser and UAI. */
final class OrderLogReader {
	public function __construct( private readonly IDatabase $db ) {
	}

	public function page( int $offset, int $limit, string $scope, ?Authority $authority = null ): array {
		$reviews = new OrderReviewStore( $this->db );
		$control = new OrderControl( $this->db );
		[ $orders, $more, $archived ] = $reviews->logPage( $offset, $limit, $scope );
		$entries = [];
		$now = time();
		foreach ( $orders as $task => $rows ) {
			$order = $control->rowForTask( $task );
			$state = OrderControl::legacyState( $rows, $now );
			$review = null;
			if ( $order ) {
				$review = $reviews->find( $order->uaio_review, true );
				$state = OrderControl::effectiveState( $order, $review, $now );
				if ( $state === 'closed' && $review && $review->uaior_phase === 'report' && $review->uaior_status === 'approved' ) {
					$state = 'confirmed';
				}
			}
			$resumeRow = $order ? clone $order : null;
			if ( $resumeRow ) { $resumeRow->uaio_state = $state; }
			$open = OrderControl::legacyHasOpenReviews( $rows );
			$results = $order ? json_decode( $order->uaio_results, true, 512, JSON_THROW_ON_ERROR ) : [];
			$plan = $order ? json_decode( $order->uaio_plan, true, 512, JSON_THROW_ON_ERROR ) : [];
			$failures = array_values( array_filter( $results,
				static fn ( $result ) => !in_array( $result['status'], [ 'confirmed', 'observed-later' ], true ) ) );
			$laterObservations = array_values( array_filter( $results,
				static fn ( $result ) => $result['status'] === 'observed-later' ) );
			$restricted = $authority && !OrderAccess::readableItems( $authority, array_merge( $failures, $laterObservations ) );
			if ( $restricted ) { foreach ( $rows as $reviewRow ) { $reviewRow->uaior_feedback = ''; } }
			$entries[] = OrderParticipants::ids( $order, $rows[0] ) + [
				'task' => $task, 'events' => OrderEvents::list( $this->db, $task ), 'state' => $state, 'engineOrderId' => $order ? (int)$order->uaio_id : null,
				'archivedAt' => $archived[$task] ?? null,
				'orderKind' => OrderLimits::kind( $plan ), 'planned' => count( $plan ), 'processed' => count( $results ),
				'canCloseLegacy' => !$order && $open,
				'canArchive' => !isset( $archived[$task] ) && OrderControl::canArchive( $order, $rows, $now, $review ),
				'canRestore' => isset( $archived[$task] ),
				'canArchiveLegacy' => !$order && !isset( $archived[$task] ) && OrderControl::canArchive( null, $rows, $now ),
				'canResume' => $resumeRow && OrderControl::canResume( $resumeRow ),
				'canClose' => $resumeRow && OrderControl::canClose( $resumeRow ),
				'canStop' => (bool)$order && !OrderControl::terminal( $state ) &&
					!in_array( $state, [ 'confirmed', 'stop-requested' ], true ),
				'reviews' => $rows,
				'detailsRestricted' => (bool)$restricted,
				'failures' => !$restricted ? $failures : [],
				'laterObservations' => !$restricted ? $laterObservations : [],
			];
		}
		return [ 'orders' => $entries, 'scope' => $scope, 'nextOffset' => $more ? $offset + $limit : null ];
	}
}
