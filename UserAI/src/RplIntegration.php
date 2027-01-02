<?php
declare( strict_types = 1 );

namespace AEWI\UserAI;

use AEWI\RefreshPageLinks\BatchPlan;
use AEWI\RefreshPageLinks\BatchStore;
use AEWI\RefreshPageLinks\Selection;
use MediaWiki\Context\IContextSource;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use InvalidArgumentException;
use RuntimeException;

/** Optional RPL integration: RPL owns scope selection and the actual refresh; UAI owns approval and execution. */
final class RplIntegration {
	public static function available(): bool {
		return ExtensionRegistry::getInstance()->isLoaded( 'RefreshPageLinks' ) &&
			is_callable( [ BatchPlan::class, 'buildForMaintenance' ] );
	}

	/** Aggregate browser/overall plan inspection, using RPL's existing read API. */
	public static function statusAvailable(): bool {
		return self::available() && method_exists( BatchStore::class, 'status' ) &&
			method_exists( BatchStore::class, 'requesterPlan' );
	}

	public static function readPlanStatus( IContextSource $ctx, Title $title ): array {
		$connection = ConnectionGate::fromRequest( $ctx->getConfig(), $ctx->getAuthority(), $ctx->getRequest() );
		return self::readVerifiedPlanStatus( $ctx, $title, $connection );
	}

	/** Internal only. The connection must come from ConnectionGate::fromRequest,
	 * never from tool arguments. Without connection approval only the actor's
	 * own plan is visible. No owner override from a client. */
	private static function readVerifiedPlanStatus( IContextSource $ctx, Title $title, ?object $connection ): array {
		$authority = $ctx->getAuthority();
		$config = $ctx->getConfig();
		if ( !self::statusAvailable() ) {
			throw new RplStatusFailure( 'provider-unavailable', 'RefreshPageLinks overall-plan read API unavailable.' );
		}
		if ( !OrderAccess::allowed( $authority ) ) {
			throw new RplStatusFailure( 'editor-required', 'UAI editor permission required.' );
		}
		$actor = $authority->getUser()->getId();
		$owner = $actor;
		if ( $connection !== null ) {
			$assigned = ConnectionGate::owner( $config, $actor );
			if ( $assigned === null || (int)$connection->uaic_owner !== $assigned ||
				(int)$connection->uaic_actor !== $actor || (int)$connection->uaic_state !== ConnectionStore::ACTIVE ||
				(int)$connection->uaic_expires <= time() ) {
				throw new RplStatusFailure( 'connection-invalid', 'Active approved requester/assistant connection required.' );
			}
			$owner = $assigned;
		} elseif ( $config->get( 'UserAIRequireConnectionApproval' ) ) {
			throw new RplStatusFailure( 'connection-invalid', 'Active approved requester/assistant connection required.' );
		}
		if ( !$authority->authorizeRead( 'read', $title ) ) {
			throw new RplStatusFailure( 'page-read-denied', 'Source page is not readable.' );
		}
		// Check only the current authenticated actor's effective rights. OAuth
		// can narrow them even when the user's group grants the same rights.
		$missing = [];
		$sessionExcluded = [];
		$allowed = $ctx->getRequest()->getSession()->getAllowedUserRights();
		foreach ( [ 'refreshpagelinks', 'refreshpagelinks-batch', 'purge', 'linkpurge' ] as $right ) {
			if ( !$authority->isAllowed( $right ) ) {
				$missing[] = $right;
				if ( $allowed !== null && !in_array( $right, $allowed, true ) ) {
					$sessionExcluded[] = $right;
				}
			}
		}
		if ( $missing ) {
			$message = 'Missing effective rights: ' . implode( ', ', $missing ) . '.';
			if ( $sessionExcluded ) {
				$message .= ' Excluded by session grants: ' . implode( ', ', $sessionExcluded ) . '.';
			}
			throw new RplStatusFailure( 'rights-missing', $message );
		}
		if ( !$authority->probablyCan( 'refreshpagelinks', $title ) ) {
			throw new RplStatusFailure( 'source-action-denied', 'RPL action not permitted on source page.' );
		}
		$state = RefreshPageLinks::pageState( $title );
		if ( !$state ) { throw new RplStatusFailure( 'page-unavailable', 'Local source page unavailable.' ); }
		$root = $state['pageId'];
		$store = new BatchStore( $authority, $owner );
		try {
			$status = $store->status( $root );
		} catch ( \AEWI\RefreshPageLinks\BatchError $e ) {
			// Only fixed provider codes may cross the API boundary.
			$code = in_array( $e->getMessage(), [ 'refreshpagelinks-denied', 'refreshpagelinks-plan-unavailable' ], true )
				? $e->getMessage() : 'provider-error';
			throw new RplStatusFailure( $code, 'RPL rejected the status query.' );
		}
		$result = [
			'title' => $title->getPrefixedText(), 'pageId' => $root, 'planOwnerId' => $owner,
			'observedAt' => gmdate( 'c' ), 'readOnly' => true
		] + $status;
		$result['canContinueViaUai'] = false;
		if ( ( $status['state'] ?? 'none' ) === 'none' ) { return $result; }
		$result['remaining'] = max( 0, $status['total'] - $status['next'] );
		$result['storedResults'] = array_sum( $status['counts'] );
		$result['snapshotConsistent'] = $result['storedResults'] === $status['next'];
		$result['unconfirmedResults'] = $result['storedResults'] - ( $status['counts']['confirmed'] ?? 0 );
		$result['rootBlockedByUnconfirmed'] = (bool)$status['complete'] && $result['unconfirmedResults'] > 0;
		// requesterPlan only validates the existing plan; it never reserves or writes.
		// A browser-origin plan is eligible only with the same owner/actor as a real order.
		if ( $connection !== null && $status['state'] === 'awaiting' && $result['snapshotConsistent'] ) {
			try {
				$info = $store->requesterPlan( $root );
				$result['canContinueViaUai'] = $info['id'] === $status['id'] &&
					$info['next'] === $status['next'] && $info['total'] === $status['total'];
			} catch ( \AEWI\RefreshPageLinks\BatchError $e ) {
				$result['continuationBlock'] = $e->getMessage();
			}
		}
		return $result;
	}

	public static function plan( Authority $authority, Title $title, string $scope, bool $allowPartial = false, int $selectionLimit = OrderLimits::MAINTENANCE,
		?int $order = null, array $additional = [], ?int $namespace = null, string $category = '',
		?array $previous = null, ?int $requester = null, ?int $orderOwner = null ): array {
		if ( !self::available() ) {
			throw new InvalidArgumentException( 'RefreshPageLinks 0.4.0 or later is required for scope selection.' );
		}
		$state = RefreshPageLinks::pageState( $title );
		if ( !$state ) { throw new InvalidArgumentException( 'The current page does not exist.' ); }
		if ( $order !== null && method_exists( BatchStore::class, 'createExternal' ) ) {
			return self::overall( $authority, $title, $state, $scope, $allowPartial, $selectionLimit,
				$order, $additional, $namespace, $category, $previous, $requester, $orderOwner );
		}
		if ( $additional || $namespace !== null || $category !== '' || $previous !== null || $requester !== null ||
			in_array( $scope, [ 'dependencies', 'dependencies-recursive', 'family-dependencies', 'family-dependencies-recursive' ], true ) ) {
			throw new InvalidArgumentException( 'RPL 0.6.0 is required for overall plans and dependency selection.' );
		}
		$status = BatchPlan::buildForMaintenance( $authority, $title, $state['pageId'], $state['revisionId'],
			$scope, $selectionLimit, $allowPartial );
		if ( !$status->isOK() ) {
			throw new InvalidArgumentException( $status->getMessage()->text() );
		}
		$selection = $status->getValue();
		$pages = $selection['pages'];
		$complete = $selection['complete'];
		$last = count( $pages ) - 1;
		$items = [];
		foreach ( $pages as $i => $page ) {
			$items[] = [
				'action' => 'refresh-page-links', 'title' => $page['title'],
				'pageId' => $page['pageid'], 'baseRevisionId' => $page['revid'],
				'summary' => 'RPL (' . $scope . '): ' . ( !$complete ? 'partial selection; root excluded' :
					( $i === $last ? 'current page last' : 'related page' ) ),
				'provider' => 'rpl', 'rplRoot' => $complete && $i === $last
			];
		}
		return [ 'items' => $items, 'complete' => $complete, 'limitExceeded' => !$complete ];
	}

	private static function overall( Authority $authority, Title $title, array $state, string $scope, bool $allowPartial,
		int $limit, int $order, array $additional, ?int $namespace, string $category, ?array $previous, ?int $requester, ?int $orderOwner ): array {
		if ( $limit < 1 || $limit > OrderLimits::MAINTENANCE ) { throw new InvalidArgumentException( 'Invalid maintenance limit.' ); }
		$planOwner = $previous['items'][0]['rplPlan']['owner'] ?? $requester ?? $orderOwner ?? $authority->getUser()->getId();
		$store = new BatchStore( $authority, $planOwner );
		$root = $state['pageId'];
		$store->assertNoOtherPlan( $root );
		if ( $previous !== null ) {
			if ( $additional || $namespace !== null || $category !== '' ) {
				throw new InvalidArgumentException( 'A continuation uses the original frozen selection; do not supply new filters or roots.' );
			}
			$first = $previous['items'][0]['rplPlan'] ?? null;
			if ( !$first || $first['root'] !== $root ) { throw new InvalidArgumentException( 'Previous order has no matching RPL overall plan.' ); }
			$info = $store->externalInfo( $root, $first['id'] );
			if ( $info['scope'] !== $scope ) { throw new InvalidArgumentException( 'Scope differs from the original overall plan.' ); }
			if ( $info['state'] === 'uai-reserved' && $info['order'] === $previous['order'] ) {
				$store->finishExternal( $root, $first['id'], $previous['order'], $previous['items'], $previous['results'] );
				$info = $store->externalInfo( $root, $first['id'] );
			}
			if ( $info['lastOrder'] !== $previous['order'] || !in_array( $info['state'], [ 'uai-awaiting', 'done' ], true ) ) {
				throw new InvalidArgumentException( 'Continue only the most recent permanently closed section.' );
			}
			$remaining = $info['total'] - $info['next'];
			if ( $remaining === 0 ) { return [ 'items' => [], 'complete' => true, 'limitExceeded' => false, 'total' => $info['total'], 'remaining' => 0 ]; }
			if ( $remaining > $limit && !$allowPartial ) {
				return [ 'items' => [], 'complete' => false, 'limitExceeded' => true, 'total' => $info['total'], 'remaining' => $remaining ];
			}
			$section = $store->reserveExternal( $root, $first['id'], $order, $limit );
		} elseif ( $requester !== null ) {
			if ( $additional || $namespace !== null || $category !== '' ) {
				throw new InvalidArgumentException( 'Requester plan continuation cannot change roots or filters.' );
			}
			$info = $store->requesterPlan( $root );
			if ( $scope !== '' && $info['scope'] !== $scope ) { throw new InvalidArgumentException( 'Scope differs from the requester plan.' ); }
			$scope = $info['scope'];
			$remaining = $info['total'] - $info['next'];
			if ( $remaining > $limit && !$allowPartial ) {
				return [ 'items' => [], 'complete' => false, 'limitExceeded' => true, 'total' => $info['total'], 'remaining' => $remaining ];
			}
			$section = $store->reserveExternal( $root, $info['id'], $order, $limit, true );
		} else {
			$catTitle = $category !== '' ? Title::newFromText( $category, NS_CATEGORY ) : null;
			if ( $category !== '' && !$catTitle ) { throw new InvalidArgumentException( 'Invalid category filter.' ); }
			$status = Selection::build( $authority, $title, $root, $state['revisionId'], $scope,
				$additional, $namespace, $catTitle );
			if ( !$status->isOK() ) { throw new InvalidArgumentException( $status->getMessage()->text() ); }
			$selection = $status->getValue();
			$total = count( $selection['pages'] );
			if ( $total > $limit && !$allowPartial ) {
				return [ 'items' => [], 'complete' => false, 'limitExceeded' => true, 'total' => $total, 'remaining' => $total ];
			}
			$section = $store->createExternal( $root, $selection, $order, $limit );
		}
		$items = [];
		$complete = $section['start'] + count( $section['pages'] ) === $section['total'];
		foreach ( $section['pages'] as $i => $page ) {
			$items[] = [ 'action' => 'refresh-page-links', 'title' => $page['title'], 'pageId' => $page['pageid'],
				'baseRevisionId' => $page['revid'], 'summary' => 'RPL (' . $scope . '): ' .
					( $page['root'] ? 'source page last' : 'related page' ), 'provider' => 'rpl', 'rplRoot' => $page['root'],
				'rplPlan' => [ 'id' => $section['id'], 'root' => $root, 'owner' => $planOwner, 'order' => $order,
					'index' => $section['start'] + $i, 'total' => $section['total'] ] ];
		}
		return [ 'items' => $items, 'complete' => $complete, 'limitExceeded' => !$complete,
			'total' => $section['total'], 'remaining' => $section['total'] - $section['start'] ];
	}

	public static function finish( Authority $authority, int $order, array $items, array $results ): void {
		$plan = $items[0]['rplPlan'] ?? null;
		if ( $plan !== null ) {
			if ( !method_exists( BatchStore::class, 'finishExternal' ) || $plan['order'] !== $order ) {
				throw new RuntimeException( 'RPL overall plan unavailable; no substitution.' );
			}
			( new BatchStore( $authority, $plan['owner'] ?? null ) )->finishExternal( $plan['root'], $plan['id'], $order, $items, $results );
		}
	}

	/** Called only by the order lifecycle under its lock, after the executor
	 * is stopped, or before revising a plan that has never been attempted. */
	public static function releaseClosed( object $row ): void {
		$items = json_decode( $row->uaio_plan, true, 512, JSON_THROW_ON_ERROR );
		$p = $items[0]['rplPlan'] ?? null;
		if ( !$p || !method_exists( BatchStore::class, 'finishExternal' ) ) { return; }
		$results = json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR );
		if ( $p['order'] !== (int)$row->uaio_id || count( $results ) !== (int)$row->uaio_next ) {
			throw new RuntimeException( 'Cannot release an uncertain RPL reservation.' );
		}
		$authority = \MediaWiki\User\User::newFromId( (int)$row->uaio_actor );
		( new BatchStore( $authority, $p['owner'] ) )->finishExternal( $p['root'], $p['id'], $p['order'], $items, $results, true );
	}

	/** Strict root-last rule: an earlier pending or failed item never licenses the root. */
	public static function rootAllowed( array $previous ): bool {
		foreach ( $previous as $r ) {
			if ( ( $r['status'] ?? '' ) !== 'confirmed' ) { return false; }
		}
		return true;
	}

	public static function run( NativeTools $native, IContextSource $ctx, Title $title, array $item,
		callable $commit, array &$result, string &$stage ): void {
		if ( !self::available() ) { throw new RuntimeException( 'Approved RPL provider unavailable; no substitution.' ); }
		if ( isset( $item['rplPlan'] ) ) {
			$p = $item['rplPlan'];
			if ( !method_exists( BatchStore::class, 'assertExternal' ) ) { throw new RuntimeException( 'RPL overall plan unavailable; no substitution.' ); }
			( new BatchStore( $ctx->getAuthority(), $p['owner'] ?? null ) )->assertExternal( $p['root'], $p['id'], $p['order'], $p['index'],
				$item['pageId'], $item['baseRevisionId'] );
		}
		$before = RefreshPageLinks::pageState( $title );
		RefreshPageLinks::assertTarget( $before, $item );
		$result['provider'] = 'rpl';
		$result['linksUpdatedBefore'] = $before['linksUpdated'];
		$commit();
		RefreshPageLinks::assertTarget( RefreshPageLinks::pageState( $title ), $item );
		$stage = 'refresh-request';
		$result['maintenanceStatus'] = 'request-unconfirmed';
		$result['refreshRequestedAt'] = gmdate( 'YmdHis' );
		$response = $native->api( [
			'action' => 'refreshpagelinks', 'title' => $item['title'],
			'pageid' => $item['pageId'], 'revid' => $item['baseRevisionId'],
			'token' => $ctx->getRequest()->getSession()->getToken()->toString(),
			'assert' => 'user', 'assertuser' => $ctx->getAuthority()->getUser()->getName(),
		], true );
		$value = $response->refreshpagelinks ?? null;
		$status = $value->status ?? null;
		if ( !in_array( $status, [ 'confirmed', 'pending', 'changed', 'failed' ], true ) ) {
			throw new RuntimeException( 'RPL did not return a verifiable result.' );
		}
		$stage = 'refresh-readback';
		$commit();
		$after = RefreshPageLinks::pageState( $title );
		$result['revisionId'] = $after['revisionId'] ?? null;
		$result['linksUpdatedAfter'] = $after['linksUpdated'] ?? null;
		$result['nativeLinkUpdateObserved'] = $status === 'confirmed';
		$result['rplStatus'] = $status;
		if ( $status === 'changed' || $after === null || $after['pageId'] !== $item['pageId'] ||
			$after['revisionId'] !== $item['baseRevisionId'] ) {
			$result['reason'] = 'RPL reported a changed page or revision; inspect before retrying.';
			$result['maintenanceStatus'] = 'request-unconfirmed';
			return;
		}
		if ( $status === 'failed' ) {
			$result['reason'] = 'RPL could not verify the request; inspect before retrying.';
			return;
		}
		if ( isset( $value->categories->before, $value->categories->after ) ) {
			$c = $value->categories;
			$result['categoryChanges'] = RefreshPageLinks::boundedDiff(
				(int)$c->before, (int)$c->after, (int)$c->addedCount, (int)$c->removedCount,
				(array)$c->added, (array)$c->removed
			);
		} else {
			$result['categoryChanges'] = [ 'complete' => false, 'reason' => 'category-snapshot-limit' ];
		}
		if ( $status === 'pending' ) {
			$result['maintenanceStatus'] = 'requested-unconfirmed';
			$result['reason'] = 'Native request acknowledged but matching LinksUpdateComplete was not observed; work may be queued. Inspect before retrying.';
			$result['continueAllowed'] = true;
			return;
		}
		$result['maintenanceStatus'] = 'native-links-confirmed';
		$result['status'] = 'confirmed';
	}
}
