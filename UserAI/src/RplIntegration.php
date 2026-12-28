<?php
declare( strict_types = 1 );

namespace AEWI\UserAI;

use AEWI\RefreshPageLinks\BatchPlan;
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

	public static function plan( Authority $authority, Title $title, string $scope, bool $allowPartial = false, int $selectionLimit = OrderLimits::MAINTENANCE ): array {
		if ( !self::available() ) {
			throw new InvalidArgumentException( 'RefreshPageLinks 0.4.0 or later is required for scope selection.' );
		}
		$state = RefreshPageLinks::pageState( $title );
		if ( !$state ) { throw new InvalidArgumentException( 'The current page does not exist.' ); }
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
