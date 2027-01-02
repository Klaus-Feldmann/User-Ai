<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\MediaWikiServices;
use InvalidArgumentException;
use RuntimeException;

/** All native Wiki operations run as the authenticated caller, never as a system user. */
final class NativeTools {
	public function __construct( private readonly IContextSource $context ) {
	}

	public static function definitions(): array {
		$data = json_decode( ToolCatalog::read( ExtensionRegistry::getInstance()->isLoaded( 'SemanticWikiSchema' ) ), false, 512, JSON_THROW_ON_ERROR );
		return array_values( array_filter( $data->tools, static fn ( $t ) => ( $t->calls[0]->operation ?? '' ) === 'native-tool' ) );
	}

	public static function validate( object $schema, object $args ): void {
		$v = new \JsonSchema\Validator();
		$v->validate( $args, $schema );
		if ( !$v->isValid() ) {
			throw new InvalidArgumentException( 'Arguments do not match tool schema: ' .
				implode( '; ', array_map( static fn ( $e ) => $e['property'] . ': ' . $e['message'], $v->getErrors() ) ) );
		}
	}

	public function api( array $params, bool $write = false ): object {
		$ctx = new DerivativeContext( $this->context );
		$ctx->setAuthority( $this->context->getAuthority() );
		$ctx->setRequest( new DerivativeRequest( $this->context->getRequest(), $params + [ 'uselang' => 'user', 'errorformat' => 'plaintext' ], $write ) );
		$api = new ApiMain( $ctx, $write, true );
		$exception = null;
		try {
			$api->execute();
		} catch ( ApiUsageException $e ) {
			$exception = $e;
		}
		$data = (object)$api->getResult()->getResultData( null, [ 'Types' => [ 'AssocAsObject' => true ], 'Strip' => 'all' ] );
		$messages = [];
		foreach ( [ 'error', 'warning' ] as $type ) {
			$entries = (array)( $data->{ $type . 's' } ?? [] );
			if ( $type === 'error' && isset( $data->error ) ) {
				$entries[] = $data->error;
			}
			if ( $exception ) {
				$entries = array_merge( $entries, $api->getErrorFormatter()->arrayFromStatus(
					$exception->getStatusValue(), $type, 'plaintext' ) );
			}
			foreach ( $entries as $entry ) {
				$entry = (array)$entry;
				// Keep the API's public diagnostic, not arbitrary response data or exception traces.
				$message = NativeApiFailure::message( $type, $entry );
				if ( count( $message ) > 1 && !in_array( $message, $messages, true ) ) {
					$messages[] = $message;
				}
			}
		}
		// Some edit hooks return a Failure result rather than throwing an API exception.
		if ( ( $data->edit->result ?? null ) === 'Failure' ) {
			$messages[] = NativeApiFailure::message( 'error', (array)$data->edit );
		}
		if ( $exception || $messages || isset( $data->error ) || isset( $data->errors ) || isset( $data->warnings ) ) {
			throw new NativeApiFailure( $messages );
		}
		return $data;
	}

	private function query( array $params ): object {
		return $this->api( [ 'action' => 'query' ] + $params );
	}

	private function localTitle( string $name, int $ns = NS_MAIN ): Title {
		$t = Title::newFromText( $name, $ns );
		if ( !$t || $t->isExternal() || $t->hasFragment() || str_contains( $name, '|' ) ) {
			throw new InvalidArgumentException( 'A single local page title is required.' );
		}
		return $t;
	}

	private function title( string $name, int $ns = NS_MAIN ): Title {
		$t = $this->localTitle( $name, $ns );
		if ( !$this->context->getAuthority()->authorizeRead( 'read', $t ) ) {
			throw new RuntimeException( 'Page is not readable.' );
		}
		return $t;
	}

	private function categoryTitle( string $name ): Title {
		$t = Title::newFromText( $name, NS_CATEGORY );
		if ( $t && $t->getNamespace() !== NS_CATEGORY ) {
			$t = Title::makeTitleSafe( NS_CATEGORY, $name );
		}
		if ( !$t || $t->getNamespace() !== NS_CATEGORY || $t->isExternal() ||
			$t->hasFragment() || str_contains( $name, '|' ) || str_contains( $name, '#' ) ) {
			throw new InvalidArgumentException( 'A single local category title is required.' );
		}
		if ( !$this->context->getAuthority()->authorizeRead( 'read', $t ) ) {
			throw new RuntimeException( 'Category is not readable.' );
		}
		return $t;
	}

	private function pages( object $r ): array {
		return array_values( (array)( $r->query->pages ?? [] ) );
	}

	private function page( object $r ): object {
		$p = $this->pages( $r )[0] ?? null;
		if ( !$p || isset( $p->missing ) || isset( $p->invalid ) || !isset( $p->pageid ) ||
			!$this->context->getAuthority()->authorizeRead( 'read', Title::newFromID( $p->pageid ) ?? $this->title( $p->title ) ) ) {
			throw new RuntimeException( 'Page unavailable or not readable.' );
		}
		return $p;
	}

	/** An authorized missing title is an ordinary result, not a failed API call. */
	private function currentPageByTitle( string $name, string $revisionProps ): object {
		$title = $this->localTitle( $name );
		$authority = $this->context->getAuthority();
		if ( !$authority->authorizeRead( 'read', $title ) ) {
			return (object)[ 'status' => 'not-readable' ];
		}
		$result = $this->query( [
			'titles' => $title->getPrefixedText(), 'prop' => 'info|revisions',
			'inprop' => 'url', 'rvprop' => $revisionProps, 'rvslots' => 'main'
		] );
		$pages = $this->pages( $result );
		$page = $pages[0] ?? null;
		if ( count( $pages ) !== 1 || !$page || isset( $page->invalid ) || !isset( $page->title ) ) {
			throw new RuntimeException( 'Unexpected native page response.' );
		}
		$returnedTitle = $this->localTitle( $page->title );
		// Check the returned title as well. Never confirm existence when access is denied.
		if ( !$authority->authorizeRead( 'read', $returnedTitle ) ) {
			return (object)[ 'status' => 'not-readable' ];
		}
		if ( isset( $page->missing ) ) {
			return (object)[ 'status' => 'missing', 'missing' => true,
				'title' => $returnedTitle->getPrefixedText(), 'ns' => $returnedTitle->getNamespace() ];
		}
		if ( !isset( $page->pageid ) || (int)$page->pageid <= 0 ) {
			throw new RuntimeException( 'Unexpected native page response.' );
		}
		if ( !$authority->authorizeRead( 'read', Title::newFromID( (int)$page->pageid ) ?? $returnedTitle ) ) {
			return (object)[ 'status' => 'not-readable' ];
		}
		$page->status = 'ok';
		return $page;
	}

	/** Read the native Scribunto error popup data of an authorized saved revision. */
	private function pageScriptErrors( string $name ): object {
		$page = $this->currentPageByTitle( $name, 'ids|timestamp|contentmodel' );
		if ( $page->status !== 'ok' ) { return $page; }
		$revision = (int)( $page->revisions[0]->revid ?? 0 );
		if ( $revision <= 0 ) { throw new RuntimeException( 'No readable current revision.' ); }
		$parsed = $this->api( [ 'action' => 'parse', 'oldid' => $revision,
			'prop' => 'revid|jsconfigvars' ] )->parse ?? null;
		if ( !$parsed || (int)( $parsed->pageid ?? 0 ) !== (int)$page->pageid ||
			(int)( $parsed->revid ?? 0 ) !== $revision || !isset( $parsed->jsconfigvars ) ) {
			throw new RuntimeException( 'Native parser response is incomplete or refers to another revision.' );
		}
		return (object)( [ 'status' => 'ok', 'title' => $page->title, 'pageId' => (int)$page->pageid,
			'revisionId' => $revision, 'source' => 'native-parser-output' ] +
			self::scriptDiagnostics( (object)$parsed->jsconfigvars ) );
	}

	/** Only Scribunto's public error popup data, not the full JS configuration or page HTML. */
	public static function scriptDiagnostics( object $vars ): array {
		$index = (array)( $vars->ScribuntoErrors ?? [] );
		// MW 1.47 emits a set (error-id => true); earlier output may be a list.
		$ids = [];
		$complete = true;
		foreach ( $index as $key => $value ) {
			$id = is_string( $value ) ? $value : (string)$key;
			if ( preg_match( '/^[a-f0-9]{8}$/D', $id ) !== 1 ) { $complete = false; continue; }
			$ids[$id] = true;
		}
		$errors = [];
		$plain = static function ( string $html ): string {
			$html = preg_replace( '~</(?:p|li|tr|div|pre|ul|ol)>|<br\b[^>]*>~i', "\n", $html );
			$html = preg_replace( '~</(?:td|th)>~i', " ", $html );
			return trim( html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		};
		foreach ( array_slice( array_keys( $ids ), 0, 40 ) as $id ) {
			$id = (string)$id;
			$html = $vars->{ 'ScribuntoErrors-' . $id } ?? null;
			if ( !is_string( $html ) || $html === '' ) {
				$errors[] = [ 'id' => $id, 'status' => 'details-unavailable' ];
				$complete = false;
				continue;
			}
			// The first paragraph is the native exception message; preserve the remaining trace.
			$message = preg_match( '~^<p>(.*?)</p>~s', $html, $m ) ? $plain( $m[1] ) : $plain( $html );
			$details = isset( $m[0] ) ? $plain( substr( $html, strlen( $m[0] ) ) ) : '';
			$truncated = strlen( $message ) > 2000 || strlen( $details ) > 4000;
			$errors[] = [ 'id' => $id, 'message' => mb_strcut( $message, 0, 2000, 'UTF-8' ),
				'details' => mb_strcut( $details, 0, 4000, 'UTF-8' ), 'truncated' => $truncated ];
			$complete = $complete && !$truncated;
		}
		return [ 'errorCount' => count( $ids ), 'errors' => $errors,
			'complete' => $complete && count( $ids ) <= 40 ];
	}

	/** Saved-page parser warnings, tracking categories and visible error boxes, not arbitrary evaluation. */
	private function pageParserErrors( string $name ): array|object {
		$page = $this->currentPageByTitle( $name, 'ids|timestamp|contentmodel' );
		if ( $page->status !== 'ok' ) { return $page; }
		$revision = (int)( $page->revisions[0]->revid ?? 0 );
		if ( $revision <= 0 ) { throw new RuntimeException( 'No readable current revision.' ); }
		$parsed = $this->api( [ 'action' => 'parse', 'oldid' => $revision,
			'prop' => 'revid|parsewarnings|categories|text' ] )->parse ?? null;
		if ( !$parsed || (int)( $parsed->pageid ?? 0 ) !== (int)$page->pageid ||
			(int)( $parsed->revid ?? 0 ) !== $revision ) {
			throw new RuntimeException( 'Native parser response is incomplete or refers to another revision.' );
		}
		$categories = [];
		foreach ( (array)( $parsed->categories ?? [] ) as $category ) {
			$key = $category->category ?? $category->{'*'} ?? null;
			if ( is_string( $key ) ) { $categories[str_replace( ' ', '_', $key )] = true; }
		}
		$tracking = [];
		foreach ( MediaWikiServices::getInstance()->getTrackingCategories()->getTrackingCategories() as $key => $entry ) {
			foreach ( $entry['cats'] as $target ) {
				if ( isset( $categories[$target->getDBkey()] ) ) {
					$tracking[] = [ 'messageKey' => $key, 'category' => Title::newFromLinkTarget( $target )->getPrefixedText() ];
				}
			}
		}
		return [ 'status' => 'ok', 'title' => $page->title, 'pageId' => (int)$page->pageid,
			'revisionId' => $revision, 'source' => 'native-parser-output',
			'trackingCategories' => array_slice( $tracking, 0, 100 ),
			'trackingCategoriesTruncated' => count( $tracking ) > 100 ] +
			self::parserDiagnostics( $parsed );
	}

	public static function parserDiagnostics( object $parsed ): array {
		$warnings = (array)( $parsed->parsewarnings ?? [] );
		$complete = count( $warnings ) <= 40;
		$boundedWarnings = [];
		foreach ( array_slice( $warnings, 0, 40 ) as $warning ) {
			if ( !is_string( $warning ) ) { $complete = false; continue; }
			$complete = $complete && strlen( $warning ) <= 2000;
			$boundedWarnings[] = mb_strcut( $warning, 0, 2000, 'UTF-8' );
		}
		$html = is_string( $parsed->text ?? null ) ? $parsed->text : ( $parsed->text->{'*'} ?? null );
		$boxes = [];
		$count = null;
		if ( is_string( $html ) && strlen( $html ) <= 4000000 ) {
			$document = new \DOMDocument();
			if ( $html === '' || $document->loadHTML( '<?xml encoding="UTF-8">' . $html,
				LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
				$xpath = new \DOMXPath( $document );
				$match = "contains(concat(' ',normalize-space(@class),' '),' cdx-message--error ') or " .
					"contains(concat(' ',normalize-space(@class),' '),' error ')";
				$nodes = $xpath->query( "//*[($match) and not(ancestor::*[$match])]" );
				$count = $nodes->length;
				foreach ( $nodes as $node ) {
					if ( count( $boxes ) >= 40 ) { break; }
					$message = trim( preg_replace( '/\s+/u', ' ', $node->textContent ) ?? $node->textContent );
					$complete = $complete && strlen( $message ) <= 2000;
					$boxes[] = mb_strcut( $message, 0, 2000, 'UTF-8' );
				}
			}
		}
		return [ 'warningCount' => count( $warnings ), 'warnings' => $boundedWarnings,
			'visibleErrorBoxCount' => $count, 'visibleErrorBoxes' => $boxes,
			'complete' => $complete && $count !== null && $count <= 40 ];
	}

	/** Read merge-safe ParserProbe metadata from the exact authorized saved revision. */
	/** Fresh profile of the same authorized saved revision used by native readers. */
	private function pageParserProfile( string $name, string $purpose = 'canonical' ): array|object {
		$page = $this->currentPageByTitle( $name, 'ids|timestamp|contentmodel' );
		if ( $page->status !== 'ok' ) { return $page; }
		$revisionId = (int)( $page->revisions[0]->revid ?? 0 );
		$services = MediaWikiServices::getInstance();
		$revision = $services->getRevisionStore()->getRevisionById( $revisionId );
		if ( !$revision || $revision->getPageId() !== (int)$page->pageid ||
			!$revision->userCan( \MediaWiki\Revision\RevisionRecord::DELETED_TEXT, $this->context->getAuthority() ) ) {
			return (object)[ 'status' => 'not-readable' ];
		}
		$model = $revision->getSlot( 'main' )->getModel();
		if ( $model !== 'wikitext' ) {
			return (object)[ 'status' => 'unsupported-content-model', 'contentModel' => $model,
				'title' => $page->title, 'revisionId' => $revisionId ];
		}
		$wikiPage = $services->getWikiPageFactory()->newFromID( (int)$page->pageid );
		if ( !$wikiPage ) { return (object)[ 'status' => 'unavailable' ]; }
		$options = $wikiPage->makeParserOptions( 'canonical' );
		if ( $purpose === 'links-update' ) { $options->setUseParsoidForLinksUpdate(); }
		if ( $purpose === 'legacy' || $purpose === 'parsoid' ) { $options->setUseParsoid( $purpose === 'parsoid' ); }
		$status = $services->getParserOutputAccess()->getParserOutput( $wikiPage, $options, $revision,
			[ \MediaWiki\Page\ParserOutputAccess::OPT_NO_CACHE => true ] );
		if ( !$status->isOK() ) { throw new RuntimeException( 'Native parser profile parse failed.' ); }
		$output = $status->getValue();
		$parser = $output->getExtensionData( 'core:parsoid-version' ) ? 'parsoid' : 'legacy';
		$requestedParser = $options->getUseParsoid() ? 'parsoid' : 'legacy';
		return [ 'status' => 'ok', 'title' => $page->title, 'pageId' => (int)$page->pageid,
			'revisionId' => $revisionId, 'revisionTimestamp' => $page->revisions[0]->timestamp ?? null,
			'measuredAt' => gmdate( 'c' ), 'source' => 'native-parser-output',
			'purpose' => $purpose, 'parser' => $parser, 'requestedParser' => $requestedParser,
			'parserMatchesRequest' => $parser === $requestedParser, 'pageParserCache' => 'bypassed',
			'contentModel' => $model ] + ParserProfile::read( $output );
	}

	private function pageProbeTests( string $name, string $purpose = 'canonical' ): array|object {
		$page = $this->currentPageByTitle( $name, 'ids|timestamp|contentmodel' );
		if ( $page->status !== 'ok' ) { return $page; }
		$revisionId = (int)( $page->revisions[0]->revid ?? 0 );
		$services = MediaWikiServices::getInstance();
		$revision = $services->getRevisionStore()->getRevisionById( $revisionId );
		if ( !$revision || $revision->getPageId() !== (int)$page->pageid ||
			!$revision->userCan( \MediaWiki\Revision\RevisionRecord::DELETED_TEXT, $this->context->getAuthority() ) ) {
			return (object)[ 'status' => 'not-readable' ];
		}
		$wikiPage = $services->getWikiPageFactory()->newFromID( (int)$page->pageid );
		if ( !$wikiPage ) { return (object)[ 'status' => 'unavailable' ]; }
		$options = $purpose === 'links-update' ? $wikiPage->makeParserOptions( 'canonical' ) : \MediaWiki\Parser\ParserOptions::newFromAnon();
		if ( $purpose === 'links-update' ) { $options->setUseParsoidForLinksUpdate(); }
		$status = $services->getParserOutputAccess()->getParserOutput( $wikiPage, $options, $revision,
			[ \MediaWiki\Page\ParserOutputAccess::OPT_NO_CACHE => true ] );
		if ( !$status->isOK() ) { throw new RuntimeException( 'ParserProbe page parse failed.' ); }
		$output = $status->getValue();
		$observations = \MediaWiki\Extension\ParserProbe\ProbeResults::read( $output );
		$categories = $output->getCategoryNames();
		$finalCategories = array_slice( $categories, 0, 100 );
		$state = RefreshPageLinks::pageState( $wikiPage->getTitle() );
		$stateMatches = $state !== null && $state['pageId'] === (int)$page->pageid && $state['revisionId'] === $revisionId;
		return [ 'status' => 'ok', 'title' => $page->title, 'pageId' => (int)$page->pageid,
			'revisionId' => $revisionId, 'source' => 'native-parser-output',
			'parser' => $output->getExtensionData( 'core:parsoid-version' ) ? 'parsoid' : 'legacy',
			'purpose' => $purpose, 'finalCategoryNames' => $finalCategories, 'finalCategoryCount' => count( $categories ),
			'finalCategoriesComplete' => count( $categories ) === count( $finalCategories ),
			'storedStateMatchesRevision' => $stateMatches, 'pageLinksUpdated' => $stateMatches ? $state['linksUpdated'] : null,
			'categoryObservationVersion' => $observations['categoryObservationVersion'] ?? 1 ] + $observations;
	}

	/** Read chart payloads from the authorized saved revision, not the complete HTML. */
	private function pageChartData( array $a ): array|object {
		$page = $this->currentPageByTitle( $a['title'], 'ids|timestamp|contentmodel' );
		if ( $page->status !== 'ok' ) { return $page; }
		$revision = (int)( $page->revisions[0]->revid ?? 0 );
		if ( $revision <= 0 ) { throw new RuntimeException( 'No readable current revision.' ); }
		$parsed = $this->api( [ 'action' => 'parse', 'oldid' => $revision,
			'prop' => 'revid|text' ] )->parse ?? null;
		if ( !$parsed || (int)( $parsed->pageid ?? 0 ) !== (int)$page->pageid ||
			(int)( $parsed->revid ?? 0 ) !== $revision ) {
			throw new RuntimeException( 'Native parser response is incomplete or refers to another revision.' );
		}
		return [ 'status' => 'ok', 'title' => $page->title, 'pageId' => (int)$page->pageid,
			'revisionId' => $revision, 'source' => 'native-parser-output' ] +
			self::chartDiagnostics( $parsed, $a['offset'] ?? 0, $a['limit'] ?? 6 );
	}

	/** Follow Chart bootstrap's attribute precedence. Preserve the native JSON spec and nulls. */
	public static function chartDiagnostics( object $parsed, int $offset = 0, int $limit = 6 ): array {
		$result = [ 'chartCount' => null, 'offset' => $offset, 'charts' => [],
			'nextOffset' => null, 'complete' => false ];
		$html = is_string( $parsed->text ?? null ) ? $parsed->text : ( $parsed->text->{'*'} ?? null );
		if ( !is_string( $html ) || strlen( $html ) > 8000000 ) {
			return $result + [ 'diagnostic' => 'parser-html-unavailable-or-too-large' ];
		}
		$document = new \DOMDocument();
		if ( $html !== '' && !$document->loadHTML( '<?xml encoding="UTF-8">' . $html,
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			return $result + [ 'diagnostic' => 'parser-html-unreadable' ];
		}
		$nodes = $document->getElementsByTagName( 'wiki-chart' );
		$result['chartCount'] = $nodes->length;
		$bytes = 0;
		$complete = $offset === 0;
		for ( $i = $offset; $i < min( $offset + $limit, $nodes->length ); $i++ ) {
			$node = $nodes->item( $i );
			$modern = $node->hasAttribute( 'data-mw-chart' );
			$legacy = $node->hasAttribute( 'data-mw' );
			$attribute = $modern && $node->getAttribute( 'data-mw-chart' ) !== 'true' ? 'data-mw-chart' : 'data-chart';
			$entry = [ 'index' => $i, 'status' => 'ok' ];
			if ( !$modern && !$legacy ) {
				$entry['status'] = 'unrecognized-chart-marker';
			} elseif ( !$node->hasAttribute( $attribute ) ) {
				$entry['status'] = 'payload-missing';
			} else {
				$raw = $node->getAttribute( $attribute );
				$entry['attribute'] = $attribute;
				$entry['payloadBytes'] = strlen( $raw );
				$entry['payloadSha256'] = hash( 'sha256', $raw );
				if ( strlen( $raw ) > 180000 ) {
					$entry['status'] = 'payload-too-large';
				} else {
					try {
						$payload = json_decode( $raw, false, 128, JSON_THROW_ON_ERROR );
						if ( !is_object( $payload ) || !is_object( $payload->spec ?? null ) ||
							!is_array( $payload->spec->series ?? null ) ) {
							$entry['status'] = 'unrecognized-payload';
						} else {
							$entry['data'] = $payload;
						}
					} catch ( \JsonException ) {
						$entry['status'] = 'invalid-json';
					}
				}
			}
			// Bound serialized output. Never shorten individual series.
			try {
				$size = strlen( json_encode( $entry, JSON_THROW_ON_ERROR ) );
			} catch ( \JsonException ) {
				unset( $entry['data'] );
				$entry['status'] = 'unserializable-payload';
				$size = strlen( json_encode( $entry, JSON_THROW_ON_ERROR ) );
			}
			if ( $size > 200000 ) {
				unset( $entry['data'] );
				$entry['status'] = 'payload-too-large';
				$size = strlen( json_encode( $entry, JSON_THROW_ON_ERROR ) );
			}
			if ( $bytes + $size > 200000 ) { break; }
			$bytes += $size;
			$result['charts'][] = $entry;
			$complete = $complete && $entry['status'] === 'ok';
		}
		$result['nextOffset'] = $i < $nodes->length ? $i : null;
		$result['complete'] = $complete && $result['nextOffset'] === null;
		return $result;
	}

	/** Inspect effective Data-namespace configuration; never return endpoints or credentials. */
	private function jsonConfigStatus( array $a ): array {
		$includeData = $a['includeData'] ?? false;
		if ( $includeData && ( !isset( $a['title'] ) || !( $a['probe'] ?? false ) ) ) {
			throw new InvalidArgumentException( 'includeData requires a Data page title and probe=true.' );
		}
		if ( !defined( 'NS_DATA' ) ) { return [ 'status' => 'data-namespace-unavailable' ]; }
		$jc = \MediaWiki\Extension\JsonConfig\JCSingleton::class;
		$describe = static function ( object $config ): array {
			$remote = $config->remote ?? null;
			$commons = $remote && ( $remote->url ?? '' ) === 'https://commons.wikimedia.org/w/api.php';
			return [ 'model' => $config->model, 'namespace' => $config->namespace,
				'isLocal' => $config->isLocal, 'storedHere' => (bool)$config->store,
				'namePattern' => $config->pattern, 'remoteConfigured' => $remote !== null,
				'remoteSource' => $remote ? ( $commons ? 'Wikimedia Commons' : 'other configured source' ) : null,
				'cacheExpirySeconds' => $config->cacheExp ];
		};
		$result = [ 'status' => 'ok', 'dataNamespace' => NS_DATA, 'models' => [] ];
		foreach ( $jc::getTitleMap()[NS_DATA] ?? [] as $config ) {
			$result['models'][] = $describe( $config );
		}
		if ( !isset( $a['title'] ) ) {
			if ( $a['probe'] ?? false ) { throw new InvalidArgumentException( 'Probe requires a Data page title.' ); }
			return $result;
		}
		$title = $this->title( $a['title'], NS_DATA );
		if ( $title->getNamespace() !== NS_DATA ) { throw new InvalidArgumentException( 'Data page required.' ); }
		$page = $this->currentPageByTitle( $title->getPrefixedText(), 'ids|contentmodel|sha1' );
		if ( $page->status === 'not-readable' ) { return [ 'status' => 'not-readable' ]; }
		$result['title'] = $title->getPrefixedText();
		$result['localPageStatus'] = $page->status;
		$result['localContentModel'] = $page->revisions[0]->slots->main->contentmodel ?? null;
		$matched = $jc::parseTitle( $title );
		$result['matchedModel'] = $matched ? $describe( $matched->getConfig() ) : null;
		$result['resolution'] = $matched ? 'not-probed' : 'no-matching-model';
		if ( $matched && ( $a['probe'] ?? false ) ) {
			$config = $matched->getConfig();
			// A diagnostic must not use a privileged remote account or query arbitrary hosts.
			if ( !$config->store && ( ( $config->remote->url ?? '' ) !== 'https://commons.wikimedia.org/w/api.php' ||
				( $config->remote->username ?? '' ) !== '' || ( $config->remote->password ?? '' ) !== '' ) ) {
				$result['resolution'] = 'probe-not-permitted-for-configured-source';
			} elseif ( $config->store && $page->status !== 'ok' ) {
				$result['resolution'] = 'local-page-missing';
			} elseif ( $config->store && isset( $page->revisions[0]->sha1hidden ) ) {
				$result['resolution'] = 'local-revision-hidden';
			} else {
				$content = $jc::getContent( $matched );
				$result['resolution'] = $content ? 'resolved' : 'unresolved';
				$result['resolvedModel'] = $content ? $content->getModel() : null;
				if ( $includeData && $content ) {
					// JsonConfig's local cache is not an authorization boundary. Compare the
					// cached source to the current authorized revision before revealing it.
					if ( $config->store ) {
						$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle(
							$title, 0, \Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
						$authorized = $revision && $revision->getId() === (int)( $page->revisions[0]->revid ?? 0 )
							? $revision->getContent( 'main', \MediaWiki\Revision\RevisionRecord::FOR_THIS_USER,
								$this->context->getAuthority() ) : null;
						if ( !$authorized instanceof \MediaWiki\Content\TextContent ||
							$authorized->getText() !== $content->getText() ) {
							$result['dataStatus'] = 'local-revision-unconfirmed';
							return $result;
						}
					}
					$result += self::jsonConfigPayload( $content );
				}
			}
		}
		if ( $includeData && !isset( $result['dataStatus'] ) ) {
			$result['dataStatus'] = $result['resolution'];
		}
		return $result;
	}

	/** The same pre-localization data as mw.ext.data.get(title, "_"), before Lua indexing. */
	public static function jsonConfigPayload( \MediaWiki\Extension\JsonConfig\JCContent $content ): array {
		$result = [ 'dataStatus' => 'ok', 'dataRepresentation' => 'jsonconfig-before-lua-conversion',
			'dataLanguage' => '_', 'contentValid' => $content->isValid() ];
		$payload = [ 'rawData' => $content->getRawData(), 'data' => $content->getData() ];
		try {
			$encoded = json_encode( $payload, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			$result['dataStatus'] = 'unserializable';
			return $result;
		}
		$result['dataBytes'] = strlen( $encoded );
		if ( $result['dataBytes'] > 200000 ) {
			$result['dataStatus'] = 'too-large';
			return $result;
		}
		return $result + $payload;
	}

	private function source( array $a ): array {
		if ( isset( $a['title'] ) ) {
			return [ 'titles' => $this->title( $a['title'] )->getPrefixedText() ];
		}
		if ( isset( $a['pageId'] ) ) {
			return [ 'pageids' => (string)$a['pageId'] ];
		}
		throw new InvalidArgumentException( 'Provide a page title or ID.' );
	}

	private function cursor( array $a, string $key ): array {
		if ( !isset( $a['continueFrom'] ) ) {
			return [];
		}
		$c = json_decode( $a['continueFrom'], true, 8, JSON_THROW_ON_ERROR );
		if ( !is_array( $c ) || count( $c ) !== 2 || !isset( $c['continue'], $c[$key] ) ||
			!is_string( $c['continue'] ) || !is_scalar( $c[$key] ) ) {
			throw new InvalidArgumentException( 'Invalid continuation.' );
		}
		return [ 'continue' => $c['continue'], $key => (string)$c[$key] ];
	}

	private function browse( array $params, array $a, string $key ): array {
		$r = $this->query( $params + $this->cursor( $a, $key ) );
		return [ 'data' => $r->query ?? (object)[], 'nextCursor' => isset( $r->continue ) ? json_encode( $r->continue, JSON_THROW_ON_ERROR ) : null ];
	}

	/** page_props may contain compressed or otherwise binary internal data. */
	public static function readablePageProperties( object $page ): object {
		if ( !isset( $page->pageprops ) ) {
			return $page;
		}
		$properties = (array)$page->pageprops;
		$omitted = [];
		foreach ( $properties as $key => $value ) {
			if ( $key === 'templatedata' ) {
				$omitted[] = [ 'name' => $key, 'reason' => 'internal-template-data', 'tool' => 'get-template-data' ];
			} elseif ( is_string( $value ) &&
				( preg_match( '//u', $value ) !== 1 || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) === 1 ) ) {
				$omitted[] = [ 'name' => $key, 'reason' => 'binary-value' ];
			} else {
				continue;
			}
			unset( $properties[$key] );
		}
		$page->pageprops = (object)$properties;
		if ( $omitted ) {
			$page->omittedPageProperties = $omitted;
		}
		return $page;
	}

	/** Read at most 50 current revisions through one native API query.
	 * Keep one result per input. No silent source truncation or redirect following.
	 */
	private function batchPages( array $a ): array {
		$byId = isset( $a['pageIds'] );
		$requested = $byId ? $a['pageIds'] : $a['titles'];
		$source = !( $a['metadataOnly'] ?? false );
		$keys = [];
		$allowed = [];
		foreach ( $requested as $i => $value ) {
			if ( $byId ) {
				$keys[$i] = (string)$value;
				$allowed[] = $value;
			} else {
				try {
					$key = $this->title( $value )->getPrefixedText();
					$keys[$i] = $key;
					$allowed[] = $key;
				} catch ( InvalidArgumentException | RuntimeException ) {
					$keys[$i] = null;
				}
			}
		}
		$map = [];
		$partial = false;
		if ( $allowed ) {
			$r = $this->query( [
				$byId ? 'pageids' : 'titles' => implode( '|', array_unique( $allowed ) ),
				'prop' => 'info|revisions', 'inprop' => 'url', 'rvslots' => 'main',
				'rvprop' => $source ? 'ids|timestamp|contentmodel|content' : 'ids|timestamp|contentmodel',
			] );
			$partial = isset( $r->continue );
			foreach ( $this->pages( $r ) as $page ) {
				$key = $byId ? (string)( $page->pageid ?? '' ) : (string)( $page->title ?? '' );
				$map[$key] = $page;
			}
		}
		$items = [];
		$bytes = 0;
		foreach ( $requested as $i => $value ) {
			$item = [ 'requested' => $value, 'status' => 'unavailable' ];
			$page = $keys[$i] === null ? null : ( $map[$keys[$i]] ?? null );
			if ( !$page && $partial && $keys[$i] !== null ) {
				$item['status'] = 'deferred';
			} elseif ( $page && !isset( $page->missing ) && !isset( $page->invalid ) && isset( $page->pageid ) ) {
				$title = Title::newFromText( $page->title );
				if ( $title && $this->context->getAuthority()->authorizeRead( 'read', $title ) ) {
					$revision = $page->revisions[0] ?? null;
					$text = $revision->slots->main->content ?? $revision->slots->main->{'*'} ?? null;
					if ( !$revision || (int)( $revision->revid ?? 0 ) !== (int)( $page->lastrevid ?? 0 ) ||
						( $source && !is_string( $text ) ) ) {
						$item['status'] = $partial ? 'deferred' : 'source-unavailable';
					} else {
						$item = [
							'requested' => $value, 'status' => 'ok', 'pageId' => (int)$page->pageid,
							'title' => $page->title, 'namespace' => (int)$page->ns,
							'redirect' => isset( $page->redirect ), 'revisionId' => (int)$revision->revid,
							'contentModel' => $revision->slots->main->contentmodel ?? $page->contentmodel ?? null,
							'url' => $page->canonicalurl ?? $page->fullurl ?? null,
						];
						if ( $source ) { $item['source'] = $text; }
						$size = strlen( json_encode( $item, JSON_THROW_ON_ERROR ) );
						// Stay below the 2 MB adapter response ceiling; never shorten source.
						if ( $size > 1200000 ) {
							$item = [ 'requested' => $value, 'status' => 'too-large' ];
						} elseif ( $bytes + $size > 1200000 ) {
							$item = [ 'requested' => $value, 'status' => 'deferred' ];
						} else {
							$bytes += $size;
						}
					}
				}
			}
			$items[] = $item;
		}
		return [ 'items' => $items, 'requested' => count( $requested ),
			'returned' => count( array_filter( $items, static fn ( $item ) => $item['status'] === 'ok' ) ) ];
	}

	/**
	 * Opt-in multi-content revision inspection. Never renders the revision, and
	 * never reads a slot's content without the caller's revision visibility rights.
	 */
	private function revisionSlots( int $id, bool $metadataOnly ): object {
		$page = $this->page( $this->query( [
			'revids' => $id, 'prop' => 'info|revisions', 'inprop' => 'url',
			'rvprop' => 'ids|timestamp|user|comment|roles|contentmodel|slotsize', 'rvslots' => '*'
		] ) );
		$info = $page->revisions[0] ?? null;
		if ( !$info || (int)( $info->revid ?? 0 ) !== $id ) {
			throw new RuntimeException( 'Revision unavailable.' );
		}
		$services = MediaWikiServices::getInstance();
		$revision = $services->getRevisionLookup()->getRevisionById( $id );
		if ( !$revision || $revision->getPageId() !== (int)$page->pageid ||
			!$this->context->getAuthority()->authorizeRead( 'read', $revision->getPage() ) ) {
			throw new RuntimeException( 'Revision unavailable or not readable.' );
		}
		$authority = $this->context->getAuthority();
		$visible = $revision->audienceCan( \MediaWiki\Revision\RevisionRecord::DELETED_TEXT,
			\MediaWiki\Revision\RevisionRecord::FOR_THIS_USER, $authority );
		// In addition to the page-specific audience check, require the explicit
		// revision visibility right before exposing source or its origin.
		$visibility = $revision->getVisibility();
		if ( $visibility & \MediaWiki\Revision\RevisionRecord::DELETED_TEXT ) {
			$visible = $visible && ( ( $visibility & \MediaWiki\Revision\RevisionRecord::DELETED_RESTRICTED )
				? $authority->isAllowedAny( 'suppressrevision', 'viewsuppressed' )
				: $authority->isAllowed( 'deletedtext' ) );
		}
		$registry = $services->getSlotRoleRegistry();
		$remaining = 500000;
		$info->slots = $info->slots ?? (object)[];
		// Native rvslots=* includes roles known to the DB even after deinstallation.
		foreach ( $info->roles ?? [] as $role ) {
			$slotInfo = $info->slots->{$role} ?? (object)[];
			$info->slots->{$role} = $slotInfo;
			$slotInfo->registered = $registry->isDefinedRole( $role );
			if ( !$visible ) {
				$slotInfo->contentStatus = 'hidden';
				continue;
			}
			try {
				$slot = $revision->getSlot( $role, \MediaWiki\Revision\RevisionRecord::FOR_THIS_USER, $authority );
				$slotInfo->originRevisionId = $slot->getOrigin();
				$slotInfo->size = $slot->getSize();
				$slotInfo->contentmodel = $slot->getModel();
				if ( $metadataOnly ) {
					$slotInfo->contentStatus = 'not-requested';
					continue;
				}
				if ( $slotInfo->size > $remaining ) {
					$slotInfo->contentStatus = 'too-large';
					continue;
				}
				$content = $revision->getContent( $role, \MediaWiki\Revision\RevisionRecord::FOR_THIS_USER, $authority );
				if ( !$content ) {
					$slotInfo->contentStatus = 'unavailable';
					continue;
				}
				$format = $content->getDefaultFormat();
				$source = $content->serialize( $format );
				if ( !is_string( $source ) || !mb_check_encoding( $source, 'UTF-8' ) ) {
					$slotInfo->contentStatus = 'unavailable';
				} elseif ( strlen( $source ) > $remaining ) {
					$slotInfo->contentStatus = 'too-large';
				} else {
					$remaining -= strlen( $source );
					$slotInfo->contentformat = $format;
					$slotInfo->content = $source;
					$slotInfo->contentStatus = 'ok';
				}
			} catch ( \Exception ) {
				// Old role/model implementations may no longer be loadable.
				$slotInfo->contentStatus = 'unavailable';
			}
		}
		return $page;
	}

	public function invoke( string $name, object $args ): mixed {
		$definition = null;
		foreach ( self::definitions() as $tool ) {
			if ( $tool->name === $name ) {
				$definition = $tool;
				break;
			}
		}
		if ( !$definition ) {
			throw new ToolUnavailable();
		}
		self::validate( $definition->inputSchema, $args );
		$a = (array)$args;
		$limit = $a['limit'] ?? 20;
		$ns = isset( $a['namespaces'] ) ? implode( '|', $a['namespaces'] ) : null;
		$info = [ 'prop' => 'info', 'inprop' => 'url' ];
		$rev = 'ids|timestamp|user|comment|contentmodel|content';
		switch ( $name ) {
			case 'rpl-get-plan-status':
				return RplIntegration::readPlanStatus( $this->context, $this->localTitle( $a['title'] ) );
			case 'get-order-log':
				$config = $this->context->getConfig();
				$authority = $this->context->getAuthority();

				if ( !ApiUserAI::isAuthorized( $config, $authority ) || !OrderAccess::allowed( $authority ) ) {
					throw new RuntimeException( 'Order log is not accessible to this account.' );
				}
				$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
				$page = ( new OrderLogReader( $db ) )->page(
					$a['offset'] ?? 0, $limit, $a['scope'] ?? 'current', $authority );
				foreach ( $page['orders'] as &$entry ) {
					if ( $entry['planned'] > OrderLimits::CONTENT ) {
						foreach ( [ 'events', 'failures', 'laterObservations' ] as $key ) {
							$entry[$key . 'Total'] = count( $entry[$key] );
							$entry[$key] = array_slice( $entry[$key], -OrderLimits::RESULT_PAGE );
						}
						$entry['largeOrderDetailsPaged'] = true;
					}
					$entry['reviews'] = array_map( static fn ( $r ) => [
						'phase' => $r->uaior_phase, 'status' => $r->uaior_status,
						'decision' => $r->uaior_decision,
						'feedback' => $r->uaior_phase === 'report' ? $r->uaior_feedback : '', 'createdAt' => (int)$r->uaior_created,
						'decidedAt' => $r->uaior_decided === null ? null : (int)$r->uaior_decided,
						'expiresAt' => (int)$r->uaior_expires,
					], $entry['reviews'] );
				}
				unset( $entry );
				return [ 'readOnly' => true, 'canManage' => true, 'actorId' => $authority->getUser()->getId() ] + $page;
			case 'sws-get-upgrade-status':
				return (new SwsUpgradeInspection($this->context))->inspect($a['afterPageId'] ?? 0, $a['limit'] ?? 25);
			case 'get-page':
				return $this->currentPageByTitle( $a['title'], ( $a['metadataOnly'] ?? false )
					? 'ids|timestamp|user|comment|contentmodel' : $rev );
			case 'get-page-by-id':
			case 'get-template-documentation':
				if ( $name === 'get-template-documentation' ) {
					$template = $this->title( $a['template'], NS_TEMPLATE )->getPrefixedText();
					$a['title'] = $a['documentationTitle'] ?? ( str_ends_with( $template, '/Doku' ) ? $template : $template . '/Doku' );
				}
				$source = $name === 'get-page-by-id' ? ( $a['includeSource'] ?? false ) : !( $a['metadataOnly'] ?? false );
				return $this->page( $this->query( $this->source( $a ) + [ 'prop' => 'info|revisions', 'inprop' => 'url',
					'rvprop' => $source ? $rev : 'ids|timestamp|user|comment|contentmodel', 'rvslots' => 'main' ] ) );
			case 'get-pages':
				return $this->batchPages( $a );
			case 'get-page-script-errors':
				return $this->pageScriptErrors( $a['title'] );
			case 'get-page-parser-profile':
				return $this->pageParserProfile( $a['title'], $a['purpose'] ?? 'canonical' );
			case 'get-page-parser-errors':
				return $this->pageParserErrors( $a['title'] );
			case 'pprobe-get-configuration':
				return ( new ParserProbeConfigurationReader( $this->context ) )->read();
			case 'pprobe-get-page-tests':
				return $this->pageProbeTests( $a['title'], $a['purpose'] ?? 'canonical' );
			case 'get-page-chart-data':
				return $this->pageChartData( $a );
			case 'get-jsonconfig-status':
				return $this->jsonConfigStatus( $a );
			case 'get-page-properties':
				$p = $this->page( $this->query( $this->source( $a ) + $info ) );
				// Use the same PageProps service as the Action API, after the page()
				// read authorization check. ApiResult already substitutes invalid UTF-8.
				$title = Title::newFromID( $p->pageid ) ?? $this->title( $p->title );
				$service = MediaWikiServices::getInstance()->getPageProps();
				$values = isset( $a['propertyNames'] ) ?
					$service->getProperties( $title, $a['propertyNames'] ) : $service->getAllProperties( $title );
				$properties = $values[$p->pageid] ?? [];
				if ( isset( $a['prefix'] ) ) {
					$properties = array_filter( $properties, static fn ( $k ) => str_starts_with( $k, $a['prefix'] ), ARRAY_FILTER_USE_KEY );
				}
				$p->pageprops = (object)$properties;
				return self::readablePageProperties( $p );
			case 'get-namespace-info':
				return $this->query( [ 'meta' => 'siteinfo', 'siprop' => 'namespaces|namespacealiases' ] )->query;
			case 'list-pages':
				return $this->browse( [ 'list' => 'allpages', 'apnamespace' => $a['namespace'], 'aplimit' => $limit,
					'apfilterredir' => $a['redirects'] ?? 'all' ] +
					( isset( $a['prefix'] ) ? [ 'apprefix' => $a['prefix'] ] : [] ), $a, 'apcontinue' );
			case 'search-page':
				$p = [ 'list' => 'search', 'srsearch' => $a['query'], 'srlimit' => $limit,
					'srprop' => ( $a['includeSnippet'] ?? false ) ? 'snippet' : '' ];
				if ( $ns !== null ) {
					$p['srnamespace'] = $ns;
				} else {
					$p['srnamespace'] = implode( '|', MediaWikiServices::getInstance()->getSearchEngineConfig()->defaultNamespaces() );
				}
				if ( isset( $a['mode'] ) ) {
					$p['srwhat'] = $a['mode'];
				}
				return SearchPageFallback::run( $p, $a,
					fn ( array $params, array $args ): array => $this->browse( $params, $args, 'sroffset' ),
					static fn (): bool => MediaWikiServices::getInstance()->getSearchEngineFactory()->create()
						instanceof \CirrusSearch\CirrusSearch );
			case 'get-category-members':
				$p = [ 'list' => 'categorymembers', 'cmtitle' => $this->categoryTitle( $a['category'] )->getPrefixedText(),
					'cmlimit' => $limit, 'cmprop' => 'ids|title|type' ];
				$group = $a['group'] ?? 'all';
				if ( $group !== 'all' ) {
					$p['cmtype'] = [ 'subcategories' => 'subcat', 'pages' => 'page', 'files' => 'file' ][$group];
				}
				if ( $ns !== null ) {
					$p['cmnamespace'] = $ns;
				}
				return $this->browse( $p, $a, 'cmcontinue' );
			case 'get-page-history':
				return $this->browse( $this->source( $a ) + [ 'prop' => 'revisions', 'rvlimit' => $limit,
					'rvprop' => 'ids|timestamp|user|comment' ], $a, 'rvcontinue' );
			case 'get-revision':
				if ( $a['includeSlots'] ?? false ) {
					return $this->revisionSlots( $a['revisionId'], $a['metadataOnly'] ?? false );
				}
				if ( $a['metadataOnly'] ?? false ) {
					$rev = 'ids|timestamp|user|comment|contentmodel';
				}
				return $this->page( $this->query( [ 'revids' => $a['revisionId'], 'prop' => 'info|revisions',
					'inprop' => 'url', 'rvprop' => $rev, 'rvslots' => 'main' ] ) );
			case 'compare-pages':
				return $this->api( [ 'action' => 'compare', 'fromrev' => $a['fromRevisionId'], 'torev' => $a['toRevisionId'],
					'prop' => 'ids|title|size|diff' ] )->compare;
			case 'check-redirects':
				$t = $this->title( $a['title'] )->getPrefixedText();
				return [ 'outgoing' => $this->query( [ 'titles' => $t, 'redirects' => 1 ] + $info )->query,
					'incoming' => $this->browse( [ 'list' => 'backlinks', 'bltitle' => $t, 'blfilterredir' => 'redirects', 'bllimit' => $limit ] +
						( $ns !== null ? [ 'blnamespace' => $ns ] : [] ), $a, 'blcontinue' ) ];
			case 'list-maintenance-pages':
				return $this->browse( [ 'list' => 'querypage', 'qppage' => $a['report'], 'qplimit' => $limit ], $a, 'qpoffset' );
			case 'list-page-usage':
				[ $module, $prefix ] = [ 'transclusions' => [ 'embeddedin', 'ei' ], 'links' => [ 'backlinks', 'bl' ], 'files' => [ 'imageusage', 'iu' ] ][$a['kind']];
				return $this->browse( [ 'list' => $module, $prefix . 'title' => $this->title( $a['title'] )->getPrefixedText(),
					$prefix . 'limit' => $limit ] + ( $ns !== null ? [ $prefix . 'namespace' => $ns ] : [] ), $a, $prefix . 'continue' );
			case 'get-file':
				return $this->page( $this->query( [ 'titles' => $this->title( $a['filename'], NS_FILE )->getPrefixedText(),
					'prop' => 'info|imageinfo', 'inprop' => 'url', 'iiprop' => 'url|size|mime|timestamp|user|sha1', 'iilimit' => 1 ] ) );
			case 'get-page-facts':
				// Query native categories per page; each continuation is exhausted.
				$pages = [];
				foreach ( $a['pageIds'] ?? $a['titles'] as $value ) {
					$source = is_int( $value ) ? [ 'pageids' => $value ] : [ 'titles' => $this->title( $value )->getPrefixedText() ];
					$cats = [];
					$cont = [];
					do {
						$r = $this->query( $source + [ 'prop' => 'categories', 'cllimit' => 'max' ] + $cont );
						$p = $this->page( $r );
						$cats = array_merge( $cats, array_column( (array)( $p->categories ?? [] ), 'title' ) );
						$cont = (array)( $r->continue ?? [] );
						if ( count( $cats ) > 10000 ) {
							throw new RuntimeException( 'Category response exceeds limit.' );
						}
					} while ( $cont );
					$pages[] = [ 'pageId' => $p->pageid, 'title' => $p->title, 'categories' => $cats ];
				}
				return [ 'pages' => $pages ];
			case 'wbb-get-wikidata-status':
				// The Bridge owns observation and page-read authorization. No additional parse or query.
				$p = [ 'action' => 'wbbwikidatastatus' ];
				foreach ( [ 'title' => 'title', 'pageId' => 'pageid', 'id' => 'id', 'property' => 'property',
					'offset' => 'offset', 'limit' => 'limit', 'snapshot' => 'snapshot' ] as $key => $param ) {
					if ( isset( $a[$key] ) ) { $p[$param] = $a[$key]; }
				}
				if ( $a['includeEntity'] ?? false ) { $p['includeentity'] = 1; }
				$data = $this->api( $p )->wbbwikidatastatus ?? null;
				if ( !is_object( $data ) || ( $data->observedOnly ?? false ) !== true ) {
					throw new RuntimeException( 'Unexpected Wikidata status response.' );
				}
				return $data;
			case 'class-read-assignments':
			case 'class-read-hierarchy':
			case 'class-read-members':
			case 'sws-get-data-view':
				$page = $this->page( $this->query( $this->source( $a ) + $info ) );
				$module = [ 'class-read-assignments' => 'classassignments', 'class-read-hierarchy' => 'classhierarchy',
					'class-read-members' => 'classmembers', 'sws-get-data-view' => 'swsbasedataview' ][$name];
				$p = [ 'action' => $module, 'pageid' => $page->pageid ];
				if ( in_array( $name, [ 'class-read-hierarchy', 'class-read-members' ], true ) ) {
					$p['structured'] = 1;
				}
				foreach ( [ 'type', 'group', 'cursor', 'subject', 'language', 'limit', 'offset' ] as $key ) {
					if ( isset( $a[$key] ) ) {
						$p[$key] = $a[$key];
					}
				}
				$data = $this->api( $p )->$module;
				if ( !( $a['includeHtml'] ?? false ) ) { unset( $data->html, $data->rootSupplement ); }
				return $data;
		}
		throw new InvalidArgumentException( 'Unknown tool.' );
	}
}
