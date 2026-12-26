<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Title\Title;
use InvalidArgumentException;
use RuntimeException;

/** Read native API data inside the current, already authorized UAI request. */
final class WikiInspection {
	public function __construct( private readonly IContextSource $context ) {
	}

	private function read( array $params ): object {
		$context = new DerivativeContext( $this->context );
		$context->setAuthority( $this->context->getAuthority() );
		$context->setRequest( new DerivativeRequest( $this->context->getRequest(), $params + [
			'uselang' => 'user',
		] ) );
		// No remote requests, no system user, and writes explicitly disabled.
		$api = new ApiMain( $context, false, true );
		$api->execute();
		$result = (object)$api->getResult()->getResultData( null, [
			'Types' => [ 'AssocAsObject' => true ], 'Strip' => 'all',
		] );
		if ( isset( $result->error ) || isset( $result->errors ) || isset( $result->warnings ) ) {
			throw new RuntimeException( 'Native MediaWiki API returned errors or warnings.' );
		}
		return $result;
	}

	public function siteInfo(): object {
		$result = $this->read( [
			'action' => 'query', 'meta' => 'siteinfo',
			'siprop' => 'general|extensions|skins|namespaces|namespacealiases',
		] );
		$query = $result->query ?? null;
		foreach ( [ 'general', 'extensions', 'skins', 'namespaces', 'namespacealiases' ] as $key ) {
			if ( !is_object( $query ) || !isset( $query->$key ) ) {
				throw new RuntimeException( 'Native siteinfo response is incomplete.' );
			}
		}
		return $query;
	}

	public function templateData( string $name, ?string $language ): array {
		if ( trim( $name ) === '' || strlen( $name ) > 255 || str_contains( $name, '|' ) ||
			( $language !== null && !preg_match( '/\A[a-zA-Z0-9-]{1,35}\z/D', $language ) ) ) {
			throw new InvalidArgumentException( 'Provide one valid template title and an optional language code.' );
		}
		$title = Title::newFromText( $name, NS_TEMPLATE );
		if ( !$title || $title->isExternal() || $title->getNamespace() !== NS_TEMPLATE || $title->hasFragment() ) {
			throw new InvalidArgumentException( 'A local template title without a fragment is required.' );
		}
		if ( !$this->context->getAuthority()->authorizeRead( 'read', $title ) ) {
			return [ 'status' => 'unreadable' ];
		}
		$pageId = $title->getArticleID();
		$identity = [ 'title' => $title->getPrefixedText(), 'pageId' => $pageId ?: null ];
		if ( !$pageId ) {
			return [ 'status' => 'missing' ] + $identity;
		}
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'TemplateData' ) ) {
			return [ 'status' => 'extension-unavailable' ] + $identity;
		}
		// Query the exact readable page, not its raw compressed page_props entry.
		// Do not enable includeMissingTitles: it guesses parameters from the source.
		$result = $this->read( [ 'action' => 'templatedata', 'pageids' => (string)$pageId ] +
			( $language === null ? [] : [ 'lang' => $language ] ) );
		if ( !isset( $result->pages ) ) {
			throw new RuntimeException( 'Native TemplateData API did not return pages.' );
		}
		$pages = (array)$result->pages;
		if ( $pages === [] ) {
			return [ 'status' => 'no-template-data' ] + $identity;
		}
		$data = $pages[$pageId] ?? null;
		if ( !is_object( $data ) || !isset( $data->params ) ) {
			throw new RuntimeException( 'Native TemplateData API returned an unexpected page.' );
		}
		unset( $data->title, $data->ns );
		return [ 'status' => 'ok' ] + $identity + [ 'templateData' => $data ];
	}
}
