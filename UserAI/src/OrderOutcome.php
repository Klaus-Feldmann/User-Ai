<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

final class OrderOutcome {
	/** Only explicit page-local API errors. Unknown/global errors still stop. */
	public static function localApiFailure( array $diagnostics ): bool {
		$local = [
			'protectedpage', 'protectedpagetext', 'namespaceprotected', 'protectednamespace-interface', 'cascadeprotected',
			'sitejsprotected', 'sitecssprotected', 'sitejsonprotected', 'customjsprotected',
			'customcssprotected', 'customjsonprotected', 'mycustomjsprotected', 'mycustomcssprotected',
			'editconflict', 'articleexists', 'pagedeleted', 'missingtitle', 'invalidtitle',
			'contentmodel-mismatch', 'badcontentmodel', 'invalidcontent', 'invalidcontentdata',
			'content-validation-error', 'contenttoobig', 'spamblacklist', 'abusefilter-disallowed',
			'abusefilter-warning', 'titleblacklist-forbidden', 'edit-hook-aborted',
		];
		$found = false;
		foreach ( $diagnostics as $d ) {
			if ( ( $d['type'] ?? '' ) !== 'error' ) { continue; }
			$code = $d['code'] ?? null;
			// A second, code-less edit Failure envelope is not a distinct error.
			if ( $code === null && count( $d ) === 1 ) { continue; }
			if ( in_array( $code, [ 'badaccess-cannotreauthenticate', 'badaccess-reauthenticate', 'reauthenticate', 'permissiondenied' ], true ) ) { continue; }
			if ( !in_array( $code, $local, true ) && !( is_string( $code ) && str_starts_with( $code, 'templatestyles-error-' ) ) ) { return false; }
			$found = true;
		}
		return $found;
	}

	/** Recognize the exact old 0.6.1 completed-but-unobserved return path.
	 * An exception during a request/commit is deliberately not included.
	 */
	public static function pendingRefresh( array $r ): bool {
		return ( $r['status'] ?? '' ) === 'unconfirmed' &&
			( $r['action'] ?? '' ) === 'refresh-page-links' &&
			( $r['maintenanceStatus'] ?? '' ) === 'requested-unconfirmed' &&
			( $r['nativeLinkUpdateObserved'] ?? null ) === false &&
			isset( $r['pageId'], $r['baseRevisionId'], $r['revisionId'] ) &&
			$r['revisionId'] === $r['baseRevisionId'] &&
			!isset( $r['stage'] ) &&
			( $r['reason'] ?? '' ) === 'Native request acknowledged but matching LinksUpdateComplete was not observed; work may be queued. Inspect before retrying.';
	}

	/** A durable result has already consumed its plan index; no replay. */
	public static function continuable( array $r ): bool {
		return in_array( $r['status'] ?? '', [ 'confirmed', 'observed-later' ], true ) ||
			( $r['continueAllowed'] ?? false ) === true || self::pendingRefresh( $r );
	}

	/** Record independent evidence without pretending the original hook was seen.
	 * Called only with an authorized primary read of the approved page.
	 */
	public static function observeLater( array $r, ?array $state ): array {
		if ( !self::pendingRefresh( $r ) || $state === null ||
			$state['pageId'] !== $r['pageId'] || $state['revisionId'] !== $r['baseRevisionId'] ) {
			return $r;
		}
		$before = $r['linksUpdatedBefore'] ?? null;
		$after = $state['linksUpdated'] ?? null;
		$last = $r['linksUpdatedAfter'] ?? null;
		// Null baseline is permitted only with a recorded request timestamp.
		if ( !is_string( $after ) || !preg_match( '/^\d{14}$/D', $after ) ||
			( $before === null && !isset( $r['refreshRequestedAt'] ) ) ||
			( $before !== null && strcmp( $after, $before ) <= 0 ) ||
			( $last !== null && strcmp( $after, $last ) <= 0 ) ||
			( isset( $r['refreshRequestedAt'] ) && strcmp( $after, $r['refreshRequestedAt'] ) < 0 ) ) {
			return $r;
		}
		$r['status'] = 'observed-later';
		$r['maintenanceStatus'] = 'links-updated-later';
		$r['continueAllowed'] = true;
		$r['followUp'] = [
			'linksUpdated' => $after, 'observedAt' => gmdate( 'YmdHis' ),
			'pageId' => $state['pageId'], 'revisionId' => $state['revisionId'],
			'evidence' => 'primary-page-links-updated',
			'originalRequestAttribution' => 'unproven',
		];
		return $r;
	}
}
