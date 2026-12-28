<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Deferred\LinksUpdate\CategoryLinksTable;
use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Deferred\LinksUpdate\LinksDeletionUpdate;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use RuntimeException;
use Wikimedia\Rdbms\IDBAccessObject;

/** A bounded native link refresh, never a content edit or an arbitrary maintenance command. */
final class RefreshPageLinks {
	private static ?array $observation = null;
	private const CATEGORY_LIMIT = 1000;
	private const DIFF_LIMIT = 8;

	/** Observe only this request's nonrecursive native update of the approved revision. */
	public static function onLinksUpdateComplete( LinksUpdate $update, mixed $ticket ): void {
		if ( self::$observation === null || $update instanceof LinksDeletionUpdate || $update->isRecursive() ) { return; }
		[ $pageId, $revisionId, $agent ] = self::$observation;
		if ( (int)$update->getPageId() === $pageId && $update->getRevisionRecord()?->getId() === $revisionId &&
			$update->getCauseAction() === 'api-purge' && $update->getCauseAgent() === $agent ) {
			self::$observation[3] = true;
		}
	}

	/** Primary read, not cached title metadata or a replica. No mutation. */
	public static function pageState( Title $title ): ?array {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest', 'page_links_updated' ] )
			->from( 'page' )->where( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )->fetchRow();
		return $row ? [ 'pageId' => (int)$row->page_id, 'revisionId' => (int)$row->page_latest,
			'linksUpdated' => $row->page_links_updated ] : null;
	}

	public static function assertTarget( ?array $state, array $item ): void {
		if ( $state === null || $state['pageId'] !== $item['pageId'] || $state['revisionId'] !== $item['baseRevisionId'] ) {
			throw new OrderItemFailure( 'Approved page identity or revision has changed; no refresh may start.' );
		}
	}

	public static function assertReadableRevision( Authority $authority, array $item ): void {
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById(
			$item['baseRevisionId'], IDBAccessObject::READ_LATEST );
		if ( !$revision || $revision->getPageId() !== $item['pageId'] ||
			!$revision->userCan( RevisionRecord::DELETED_TEXT, $authority ) ) {
			throw new OrderItemFailure( 'The approved revision is not readable.' );
		}
	}

	/** Limit diagnostic data, not the actual native update. */
	private static function categories( int $pageId ): ?array {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase( CategoryLinksTable::VIRTUAL_DOMAIN );
		$keys = $db->newSelectQueryBuilder()->select( 'lt_title' )->from( 'categorylinks' )
			->join( 'linktarget', null, 'lt_id=cl_target_id' )->where( [ 'cl_from' => $pageId, 'lt_namespace' => NS_CATEGORY ] )
			->orderBy( 'lt_title' )->limit( self::CATEGORY_LIMIT + 1 )->caller( __METHOD__ )->fetchFieldValues();
		return count( $keys ) > self::CATEGORY_LIMIT ? null : array_map(
			static fn ( $key ) => Title::makeTitle( NS_CATEGORY, $key )->getPrefixedText(), $keys );
	}

	public static function categoryDiff( ?array $before, ?array $after ): array {
		if ( $before === null || $after === null ) { return [ 'complete' => false, 'reason' => 'category-snapshot-limit' ]; }
		$added = array_values( array_diff( $after, $before ) );
		$removed = array_values( array_diff( $before, $after ) );
		return self::boundedDiff( count( $before ), count( $after ), count( $added ), count( $removed ), $added, $removed );
	}

	/** Cap diagnostic names, not counts or the native update; large orders remain storable. */
	public static function boundedDiff( int $before, int $after, int $addedCount, int $removedCount,
		array $added, array $removed ): array {
		$names = [];
		foreach ( [ 'added' => $added, 'removed' => $removed ] as $key => $list ) {
			$names[$key] = [];
			foreach ( array_slice( $list, 0, self::DIFF_LIMIT ) as $name ) {
				if ( !is_string( $name ) ) { continue; }
				$next = [ ...$names[$key], $name ];
				if ( strlen( json_encode( $next, JSON_THROW_ON_ERROR ) ) > 512 ) { break; }
				$names[$key] = $next;
			}
		}
		return [ 'complete' => $addedCount === count( $names['added'] ) && $removedCount === count( $names['removed'] ),
			'beforeCount' => $before, 'afterCount' => $after, 'addedCount' => $addedCount, 'removedCount' => $removedCount,
			'added' => $names['added'], 'removed' => $names['removed'] ];
	}

	/** Recheck consumed pending results without issuing another purge. */
	public static function reconcile( array $results, Authority $authority ): array {
		foreach ( $results as &$r ) {
			if ( !OrderOutcome::pendingRefresh( $r ) ) { continue; }
			$title = Title::newFromText( $r['title'] );
			if ( !$title || !$authority->authorizeRead( 'read', $title ) ) { continue; }
			try {
				self::assertReadableRevision( $authority, $r );
			} catch ( OrderItemFailure ) { continue; }
			$r = OrderOutcome::observeLater( $r, self::pageState( $title ) );
		}
		unset( $r );
		return $results;
	}

	/** Called only after the immutable order claim is committed. A native acknowledgement is not proof. */
	public static function run( NativeTools $native, Title $title, array $item, string $agent,
		callable $commit, array &$result, string &$stage ): void {
		$result['action'] = 'refresh-page-links';
		$result['pageId'] = $item['pageId'];
		$result['baseRevisionId'] = $item['baseRevisionId'];
		$result['maintenanceStatus'] = 'not-requested';
		$before = self::pageState( $title );
		self::assertTarget( $before, $item );
		$result['linksUpdatedBefore'] = $before['linksUpdated'];
		$categoriesBefore = self::categories( $item['pageId'] );
		// Close the snapshot transaction before queuing any native work. Recheck the approved revision.
		$commit();
		self::assertTarget( self::pageState( $title ), $item );
		self::$observation = [ $item['pageId'], $item['baseRevisionId'], $agent, false ];
		try {
			$stage = 'refresh-request';
			$result['maintenanceStatus'] = 'request-unconfirmed';
			$result['refreshRequestedAt'] = gmdate( 'YmdHis' );
			$response = $native->api( [ 'action' => 'purge', 'pageids' => $item['pageId'],
				'forcelinkupdate' => 1, 'assert' => 'user', 'assertuser' => $agent ], true );
			$entry = $response->purge[0] ?? null;
			if ( !$entry || ( $entry->purged ?? false ) !== true || ( $entry->linkupdate ?? false ) !== true ||
				( $entry->title ?? null ) !== $item['title'] ) {
				throw new RuntimeException( 'Native link refresh was not acknowledged for the approved title.' );
			}
			$result['maintenanceStatus'] = 'requested-unconfirmed';
			$stage = 'refresh-completion';
			// The core purge API defers its work. Finish the request-owned updates outside the order lock.
			$commit();
			DeferredUpdates::doUpdates();
			$commit();
			$stage = 'refresh-readback';
			$after = self::pageState( $title );
			$result['revisionId'] = $after['revisionId'] ?? null;
			$result['linksUpdatedAfter'] = $after['linksUpdated'] ?? null;
			$result['nativeLinkUpdateObserved'] = self::$observation[3];
			if ( $after === null || $after['pageId'] !== $item['pageId'] || $after['revisionId'] !== $item['baseRevisionId'] ) {
				$result['reason'] = 'Page identity or revision changed during refresh; inspect before retrying.';
				$result['continueAllowed'] = true;
				return;
			}
			$result['categoryChanges'] = self::categoryDiff( $categoriesBefore, self::categories( $item['pageId'] ) );
			if ( !self::$observation[3] ) {
				$result['reason'] = 'Native request acknowledged but matching LinksUpdateComplete was not observed; work may be queued. Inspect before retrying.';
				$result['continueAllowed'] = true;
				return;
			}
			$result['maintenanceStatus'] = 'native-links-confirmed';
			$result['status'] = 'confirmed';
			// Independent jobs (SWS, search etc.) are not certified by this observation.
		} finally {
			self::$observation = null;
		}
	}
}
