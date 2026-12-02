<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use AEWI\SWS\Domain\Identity\SchemaId;
use AEWI\SWS\Domain\Rdf\Iri;
use AEWI\SWS\Domain\Rdf\RdfNamespaces;
use AEWI\SWS\Domain\Schema\SchemaName;
use AEWI\SWS\Domain\Schema\SchemaReference;
use AEWI\SWS\Domain\Subject\SubjectId;
use AEWI\SWS\GraphDatabasePlugins\Sparql\Application\Exception\SparqlQueryException;
use AEWI\SWS\GraphDatabasePlugins\Sparql\Application\SparqlQueryLimits;
use AEWI\SWS\GraphDatabasePlugins\Sparql\Application\SparqlQueryRequest;
use AEWI\SWS\SWSExtension;
use InvalidArgumentException;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;

final class EntityGraphSearch {

	public static function getCandidates( object $schema, array $query, Authority $authority ): array {
		$sws = SWSExtension::getInstance();
		$plugin = $sws->getFirstSparqlPlugin();
		if ( $plugin === null || !method_exists( $sws, 'getRdfNamespaces' ) ) {
			return [ 'reason' => 'graph-unavailable' ];
		}
		$namespaces = $sws->getRdfNamespaces();
		$offset = self::offset( $query );
		if ( $offset === null ) {
			return [ 'reason' => 'invalid-cursor' ];
		}
		$sparql = self::buildQuery( $namespaces, $schema, $query, $offset );
		if ( $sparql === null ) {
			return [ 'reason' => 'unsupported-graph-filter' ];
		}
		$user = MediaWikiServices::getInstance()->getUserFactory()->newFromAuthority( $authority );
		if ( $user->pingLimiter( 'sws-query' ) ) {
			return [ 'reason' => 'graph-rate-limited' ];
		}
		try {
			$document = $plugin->newQueryService( $authority )->execute( new SparqlQueryRequest(
				$sparql,
				SparqlQueryLimits::forUser( $user )
			) )->document;
		} catch ( SparqlQueryException ) {
			return [ 'reason' => 'graph-query-failed' ];
		}
		return self::readPage( $namespaces, $document, $query, $offset );
	}

	public static function buildQuery( RdfNamespaces $namespaces, object $schema, array $query, int $offset ): ?string {
		$reference = isset( $schema->id )
			? SchemaReference::identified( new SchemaId( $schema->id ) )
			: SchemaReference::local( new SchemaName( $query['schema'] ) );
		$class = ( $reference->id === null
			? $namespaces->schemaClass( $reference->name )
			: $namespaces->identifiedSchemaClass( $reference->id ) )->value;
		if ( !Iri::isSafeAbsolute( $class ) ) {
			return null;
		}
		$patterns = [ "?entity a <$class> ." ];
		if ( $query['descriptionContains'] !== '' ) {
			$patterns[] = self::pattern( RdfNamespaces::RDFS . 'comment', 0, 'contains', $query['descriptionContains'] );
		}
		foreach ( $query['filters'] as $index => $filter ) {
			if ( ( $schema->propertyDefinitions->{$filter['field']}->type ?? null ) !== 'text'
				|| !is_string( $filter['value'] ) ) {
				continue;
			}
			$predicate = $namespaces->propertyForSchema( $filter['field'], $reference )->value;
			if ( !Iri::isSafeAbsolute( $predicate ) ) {
				return null;
			}
			$patterns[] = self::pattern( $predicate, $index + 1, $filter['operator'], $filter['value'] );
		}
		if ( count( $patterns ) === 1 ) {
			return null;
		}

		$graphPrefix = self::literal( $namespaces->baseUri . '/graph/native/page/' );
		$subjectPrefix = self::literal( $namespaces->subjectIriBase() );
		$body = implode( "\n", $patterns );
		$limit = $query['limit'] + 1;
		return "SELECT DISTINCT ?entity WHERE {\nGRAPH ?graph {\n$body\n}\n"
			. "FILTER(STRSTARTS(STR(?graph), $graphPrefix) && STRSTARTS(STR(?entity), $subjectPrefix))\n"
			. "} ORDER BY STR(?entity) LIMIT $limit OFFSET $offset";
	}

	private static function pattern( string $predicate, int $index, string $operator, string $value ): string {
		$variable = '?value' . $index;
		$literal = self::literal( $value );
		$condition = $operator === 'equals'
			? "STR($variable) = $literal"
			: "CONTAINS(LCASE(STR($variable)), LCASE($literal))";
		return "?entity <$predicate> $variable . FILTER($condition)";
	}

	private static function literal( string $value ): string {
		return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public static function readPage( RdfNamespaces $namespaces, array $document, array $query, int $offset ): array {
		$bindings = $document['results']['bindings'] ?? null;
		if ( !is_array( $bindings ) || count( $bindings ) > $query['limit'] + 1 ) {
			return [ 'reason' => 'graph-query-failed' ];
		}
		$ids = [];
		foreach ( array_slice( $bindings, 0, $query['limit'] ) as $binding ) {
			$uri = $binding['entity']['value'] ?? null;
			$prefix = $namespaces->subjectIriBase();
			if ( ( $binding['entity']['type'] ?? null ) !== 'uri' || !is_string( $uri ) || !str_starts_with( $uri, $prefix ) ) {
				return [ 'reason' => 'graph-query-failed' ];
			}
			try {
				$ids[] = ( new SubjectId( substr( $uri, strlen( $prefix ) ) ) )->text;
			} catch ( InvalidArgumentException ) {
				return [ 'reason' => 'graph-query-failed' ];
			}
		}
		return [
			'ids' => $ids,
			'nextCursor' => count( $bindings ) > $query['limit']
				? 'graph:' . self::queryHash( $query ) . ':' . ( $offset + $query['limit'] )
				: null,
		];
	}

	public static function isGraphCursor( string $cursor ): bool {
		return str_starts_with( $cursor, 'graph:' );
	}

	private static function offset( array $query ): ?int {
		if ( $query['cursor'] === '' ) {
			return 0;
		}
		if ( !preg_match( '/\Agraph:([0-9a-f]{64}):([1-9][0-9]{0,8})\z/', $query['cursor'], $parts )
			|| $parts[1] !== self::queryHash( $query ) ) {
			return null;
		}
		return (int)$parts[2];
	}

	private static function queryHash( array $query ): string {
		return hash( 'sha256', json_encode( [ $query['schema'], $query['descriptionContains'], $query['filters'] ], JSON_THROW_ON_ERROR ) );
	}
}
