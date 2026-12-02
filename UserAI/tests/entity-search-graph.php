<?php

declare( strict_types = 1 );

use AEWI\SWS\Domain\Rdf\RdfNamespaces;
use AEWI\UserAI\EntityGraphSearch;
use AEWI\UserAI\EntitySearch;

$sws = $argv[1] ?? throw new RuntimeException( 'Pass the SWS checkout as argument.' );
spl_autoload_register( static function ( string $class ) use ( $sws ): void {
	if ( str_starts_with( $class, 'AEWI\\SWS\\' ) ) {
		require_once $sws . '/src/' . str_replace( '\\', '/', substr( $class, strlen( 'AEWI\\SWS\\' ) ) ) . '.php';
	}
} );
require_once __DIR__ . '/../src/EntityGraphSearch.php';
require_once __DIR__ . '/../src/EntitySearch.php';

$namespaces = new RdfNamespaces( 'https://test.wiki' );
$schema = json_decode( '{"id":"S1","propertyDefinitions":{"Herkunft":{"type":"text"},"Geburtsort":{"type":"page"}}}' );
$query = [
	'schema' => 'S1', 'limit' => 2, 'cursor' => '', 'descriptionContains' => '', 'fields' => [], 'strategy' => 'graph',
	'filters' => [
		[ 'field' => 'Herkunft', 'operator' => 'contains', 'value' => "Text \"mit\"\nZeilenwechsel" ],
		[ 'field' => 'Geburtsort', 'operator' => 'equals', 'value' => 'Beispielstadt' ],
	],
];
EntitySearch::validate( $query );
$sparql = EntityGraphSearch::buildQuery( $namespaces, $schema, $query, 0 );
$description = EntityGraphSearch::buildQuery( $namespaces, $schema,
	array_replace( $query, [ 'filters' => [], 'descriptionContains' => 'Forschung' ] ), 2 );
$binding = static fn ( string $iri ) => [ 'entity' => [ 'type' => 'uri', 'value' => $iri ] ];
$results = static fn ( array $rows ) => [ 'results' => [ 'bindings' => $rows ] ];
$page = EntityGraphSearch::readPage( $namespaces, $results( [
	$binding( 'https://test.wiki/entity/E1' ), $binding( 'https://test.wiki/entity/E2' ), $binding( 'https://test.wiki/entity/E3' ),
] ), $query, 0 );
$cases = [
	'uses the discovered schema and field' => str_contains( $sparql, '<https://test.wiki/schema-id/S1/field/Herkunft>' ),
	'uses only native graph data' => str_contains( $sparql, 'https://test.wiki/graph/native/page/' ),
	'puts untrusted text in a literal' => str_contains( $sparql, 'LCASE("Text \\"mit\\"\\nZeilenwechsel")' ),
	'leaves non-text filters for verification' => !str_contains( $sparql, 'Geburtsort' ) &&
		!EntitySearch::matches( [], [ 'Herkunft' => [ 'value' => $query['filters'][0]['value'] ] ], $query ),
	'queries own entity description' => str_contains( $description, '#comment>' ) && str_ends_with( $description, 'LIMIT 3 OFFSET 2' ),
	'unsupported filter returns no graph query' => EntityGraphSearch::buildQuery( $namespaces, $schema,
		array_replace( $query, [ 'filters' => [ $query['filters'][1] ] ] ), 0 ) === null,
	'local graph candidate ids are paginated' => $page['ids'] === [ 'E1', 'E2' ] && EntityGraphSearch::isGraphCursor( $page['nextCursor'] ),
	'an empty page is distinguishable from backend failure' => EntityGraphSearch::readPage( $namespaces, $results( [] ), $query, 0 ) ===
		[ 'ids' => [], 'nextCursor' => null ],
	'foreign graph data is rejected' => EntityGraphSearch::readPage( $namespaces, $results( [
		$binding( 'https://another.wiki/entity/E1' ),
	] ), $query, 0 ) === [ 'reason' => 'graph-query-failed' ],
];
foreach ( $cases as $label => $passed ) {
	if ( !$passed ) {
		throw new RuntimeException( "Failed: $label" );
	}
}
echo count( $cases ) . " graph candidate checks passed.\n";
