<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use AEWI\SWS\EntryPoints\ClassificationLookup;
use AEWI\SWS\EntryPoints\ClassificationTypeStore;
use AEWI\SWS\EntryPoints\ClassificationValue;
use AEWI\SWS\EntryPoints\PageClassification;
use InvalidArgumentException;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\LikeValue;

final class ClassificationReader {

	public static function available(): bool {
		return class_exists( ClassificationLookup::class ) && class_exists( ClassificationTypeStore::class ) &&
			class_exists( ClassificationValue::class ) && method_exists( PageClassification::class, 'pair' );
	}

	public function read( Authority $authority, array $query ): ?array {
		$pageId = $query['pageid'] ?? null;
		$title = $query['classificationtitle'] ?? null;
		$name = $query['name'] ?? null;
		$value = $query['classificationvalue'] ?? null;
		$limit = $query['classificationlimit'];
		$cursor = $query['cursor'] ?? '';
		if ( $pageId !== null || $title !== null ) {
			if ( ( $pageId !== null && $title !== null ) || $name !== null || $value !== null || $cursor !== '' ) {
				throw new InvalidArgumentException( 'A page query cannot be combined with a name, value or cursor.' );
			}
			return $this->forPage( $authority, $pageId, $title );
		}
		if ( $name === null && $value !== null ) {
			throw new InvalidArgumentException( 'A value requires a name.' );
		}
		if ( $name !== null ) {
			$pair = PageClassification::pair( $name, $value ?? '1', false );
			if ( $pair === null ) {
				throw new InvalidArgumentException( 'Invalid classification name or value.' );
			}
			$name = $pair[0];
			$value = $value === null ? null : $pair[1];
		}
		$key = hash( 'sha256', json_encode( [ $name, $value, $limit ], JSON_THROW_ON_ERROR ) );
		$position = 0;
		if ( $cursor !== '' ) {
			if ( !preg_match( '/^' . $key . '\.([1-9][0-9]{0,15})$/D', $cursor, $parts ) ) {
				throw new InvalidArgumentException( 'Invalid classification cursor.' );
			}
			$position = (int)$parts[1];
		}
		$lookup = new ClassificationLookup();
		if ( $value !== null ) {
			$results = $lookup->pages( $authority, $name, $value, $position, $limit );
			$rows = [];
			foreach ( $results['pages'] as $id => $match ) {
				$rows[] = $this->pageInfo( $match, $id );
			}
			return [
				'mode' => 'pages', 'name' => $name, 'value' => $value, 'pages' => $rows,
				'nextCursor' => $results['next'] === null ? null : $key . '.' . $results['next'],
			];
		}
		$types = ( new ClassificationTypeStore() )->load();
		$counts = $lookup->counts( $authority, $name );
		$keys = array_keys( $counts );
		$type = $name === null ? null : ( $types[$name] ?? 'text' );
		if ( $name !== null ) {
			$keys = array_map( static fn ( $key ) => (string)$key, $keys );
			$typed = [];
			foreach ( $keys as $raw ) {
				$typed[$raw] = new ClassificationValue( $type, $raw );
			}
			usort( $keys, static fn ( string $a, string $b ) => ClassificationValue::compare( $typed[$a], $typed[$b] )
				?: strcmp( $a, $b ) );
		}
		$rows = [];
		foreach ( array_slice( $keys, $position, $limit ) as $label ) {
			$label = (string)$label;
			$rows[] = $name === null
				? [ 'name' => $label, 'datatype' => $types[$label] ?? 'text', 'pageCount' => $counts[$label] ]
				: $this->valueInfo( $name, $label, $type ) + [ 'pageCount' => $counts[$label] ];
		}
		$next = $position + $limit;
		return [
			'mode' => $name === null ? 'names' : 'values',
			...( $name === null ? [] : [ 'name' => $name ] ),
			'rows' => $rows, 'nextCursor' => $next < count( $keys ) ? $key . '.' . $next : null,
		];
	}

	private function forPage( Authority $authority, ?int $pageId, ?string $pageTitle ): ?array {
		if ( $pageId === null ) {
			$title = Title::newFromText( $pageTitle );
			if ( $title === null || $title->isExternal() || !$title->canExist() || $title->getFragment() !== '' ) {
				throw new InvalidArgumentException( 'Invalid wiki page title.' );
			}
			$condition = [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ];
		} else {
			$condition = [ 'page_id' => $pageId ];
		}
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest', 'rev_deleted',
				// Check access to the current revision even when it has no classification projection.
				'indexed_revision' => 'page_latest', 'stamp_revision' => 'stamp.pp_value', 'pair' => 'pair.pp_value' ] )
			->from( 'page' )
			->join( 'revision', null, 'rev_id = page_latest' )
			->leftJoin( 'page_props', 'stamp', [ 'stamp.pp_page = page_id', 'stamp.pp_propname' => PageClassification::REVISION ] )
			->leftJoin( 'page_props', 'pair', [
				'pair.pp_page = page_id',
				$db->expr( 'pair.pp_propname', 'LIKE', new LikeValue( PageClassification::PREFIX, $db->anyString() ) ),
				$db->expr( 'pair.pp_propname', '!=', PageClassification::REVISION ),
			] )->where( $condition )->orderBy( 'pair.pp_propname' )->caller( __METHOD__ )->fetchResultSet();
		$result = null;
		$types = [];
		foreach ( $rows as $row ) {
			if ( $result === null ) {
				$title = ClassificationLookup::readableTitle( $row, $authority );
				if ( $title === null ) {
					return null;
				}
				$current = (string)$row->stamp_revision === (string)$row->page_latest;
				$result = [ 'mode' => 'page' ] + $this->pageInfo( $title, (int)$row->page_id ) + [
					'revisionId' => (int)$row->page_latest,
					'indexStatus' => $current ? 'current' : 'unconfirmed',
					'rows' => [],
				];
				if ( !$current ) {
					return $result;
				}
				$types = ( new ClassificationTypeStore() )->load();
			}
			$pair = json_decode( (string)$row->pair, true );
			if ( is_array( $pair ) && is_string( $pair[0] ?? null ) && is_string( $pair[1] ?? null ) ) {
				$result['rows'][] = $this->valueInfo( $pair[0], $pair[1], $types[$pair[0]] ?? 'text' );
			}
		}
		return $result;
	}

	private function pageInfo( Title $title, int $id ): array {
		return [ 'pageId' => $id, 'title' => $title->getPrefixedText(), 'url' => $title->getCanonicalURL() ];
	}

	private function valueInfo( string $name, string $value, string $type ): array {
		$typed = new ClassificationValue( $type, $value );
		return [
			'name' => $name, 'value' => $value, 'datatype' => $type, 'valid' => $typed->sortKey !== null,
			'label' => $typed->label( MediaWikiServices::getInstance()->getContentLanguage() ),
			'url' => $typed->url( $name, true ),
			...( $type === 'number' && $typed->sortKey !== null ? [ 'number' => $typed->sortKey ] : [] ),
		];
	}
}
