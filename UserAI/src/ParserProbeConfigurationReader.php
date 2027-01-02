<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\ParserProbe\CategoryPolicy;
use MediaWiki\Extension\ParserProbe\ProbeFunctions;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use RuntimeException;
use Wikimedia\Rdbms\IDBAccessObject;

/** Read the effective policy, not an independently interpreted copy of the JSON. */
final class ParserProbeConfigurationReader {
	public function __construct( private readonly IContextSource $context ) {
	}

	public static function available(): bool {
		return ExtensionRegistry::getInstance()->isLoaded( 'ParserProbe' )
			&& method_exists( CategoryPolicy::class, 'read' )
			&& method_exists( CategoryPolicy::class, 'title' )
			&& method_exists( ProbeFunctions::class, 'trackingKeys' );
	}

	private static function link( Title $title ): array {
		return [
			'title' => $title->getPrefixedText(),
			'dbKey' => $title->getDBkey(),
			'url' => $title->getCanonicalURL(),
		];
	}

	private function mapping( string $key, array $registered ): array {
		$categories = [];
		foreach ( $registered[$key]['cats'] ?? [] as $category ) {
			$catTitle = Title::newFromLinkTarget( $category );
			$categories[$catTitle->getPrefixedDBkey()] = self::link( $catTitle );
		}
		return [
			'trackingKey' => $key,
			'message' => self::link( Title::makeTitle( NS_MEDIAWIKI, $key ) ),
			'registered' => isset( $registered[$key] ),
			'categories' => array_values( $categories ),
		];
	}

	public function read(): array {
		if ( !self::available() ) {
			throw new ToolUnavailable();
		}
		$authority = $this->context->getAuthority();
		$title = CategoryPolicy::title();
		if ( !$authority->authorizeRead( 'read', $title ) ) {
			throw new RuntimeException( 'ParserProbe configuration is not readable.' );
		}
		$services = MediaWikiServices::getInstance();
		$snapshot = $services->getService( 'ParserProbe.CategoryPolicy' )->read();
		if ( $snapshot['source'] === 'unavailable' ) {
			throw new RuntimeException( 'ParserProbe configuration could not be read.' );
		}
		// Check the exact revision before exposing its effective data.
		if ( $snapshot['source'] === 'wiki' ) {
			$revision = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
			if ( !$revision || $revision->getId() !== $snapshot['revisionId'] ||
				$revision->getPageId() !== $snapshot['pageId'] ||
				!$revision->audienceCan( RevisionRecord::DELETED_TEXT, RevisionRecord::FOR_THIS_USER, $authority ) ) {
				throw new RuntimeException( 'ParserProbe configuration revision unavailable or not readable.' );
			}
			$visibility = $revision->getVisibility();
			if ( ( $visibility & RevisionRecord::DELETED_TEXT ) &&
				!( ( $visibility & RevisionRecord::DELETED_RESTRICTED )
					? $authority->isAllowedAny( 'suppressrevision', 'viewsuppressed' )
					: $authority->isAllowed( 'deletedtext' ) ) ) {
				throw new RuntimeException( 'ParserProbe configuration revision unavailable or not readable.' );
			}
		}
		$registered = $services->getTrackingCategories()->getTrackingCategories();
		$functions = [];
		foreach ( ProbeFunctions::trackingKeys() as $key ) {
			$functions[] = $this->mapping( $key, $registered ) + [
				'label' => $this->context->msg( $key . '-label' )->text(),
			];
		}
		$policy = $snapshot['policy'];
		$native = [];
		foreach ( $policy['allowedTrackingKeys'] as $key ) {
			// Avoid repeating URLs for unregistered keys; the policy retains every key.
			if ( isset( $registered[$key] ) ) {
				$native[] = $this->mapping( $key, $registered );
			}
		}
		return [
			'readOnly' => true,
			'status' => $snapshot['valid'] ? 'ok' : 'invalid',
			'configuration' => self::link( $title ),
			'source' => $snapshot['source'],
			'valid' => $snapshot['valid'],
			'pageId' => $snapshot['pageId'],
			'revisionId' => $snapshot['revisionId'],
			'policy' => $policy,
			'functions' => $functions,
			'allowedNativeTrackingCategories' => $native,
			'unregisteredAllowedTrackingKeys' => array_values( array_diff(
				$policy['allowedTrackingKeys'], array_keys( $registered )
			) ),
		];
	}
}
