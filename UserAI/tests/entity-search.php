<?php

declare( strict_types = 1 );

use AEWI\UserAI\EntitySearch;

require_once __DIR__ . '/../src/EntitySearch.php';

$category = 'Kategorie:SWS Entität überarbeiten';
$descriptions = [ 'de' => 'Prüfbeispiel für ein Efeuzitat im Fließtext.' ];
$statements = [
	'FK2' => [ 'value' => [ 'Kurzbeschreibung' ] ],
	'FK3' => [ 'value' => [ $category ] ],
];
$query = [
	'schema' => 'S11',
	'cursor' => '',
	'limit' => 5,
	'descriptionContains' => 'EFEUZITAT',
	'fields' => [ 'FK3' ],
	'filters' => [ [ 'field' => 'FK3', 'operator' => 'equals', 'value' => $category ] ],
];
EntitySearch::validate( $query );

$definitions = [
	'FK2' => (object)[ 'labels' => (object)[ 'de' => 'Kurzbeschreibung', 'en' => 'Short description' ] ],
	'FK3' => (object)[ 'labels' => (object)[ 'de' => 'Hauptkategorie', 'en' => 'Category' ] ],
	'FK4' => (object)[ 'labels' => (object)[ 'de' => 'Kategoriezusatz', 'en' => 'Category' ] ],
];
$localizedQuery = $query;
$localizedQuery['fields'] = [ 'Kurzbeschreibung', 'FK3' ];
$localizedQuery['filters'][0]['field'] = 'Hauptkategorie';
$resolution = EntitySearch::resolveFields( $localizedQuery, $definitions );
$ambiguousQuery = array_replace( $query, [ 'fields' => [ 'Category' ] ] );
$unknownQuery = array_replace( $query, [ 'fields' => [ 'Unknown' ] ] );
$englishQuery = array_replace( $query, [ 'fields' => [ 'Short description' ] ] );

$derived = [
	'descriptions' => $descriptions,
	'statements' => (object)[ 'FK2' => $statements['FK2'] ],
	'wikitextStatements' => (object)[ 'FK3' => $statements['FK3'], 'hidden' => [ 'value' => [ 'Omitted' ] ] ],
];
$withManual = $derived;
$withManual['statements'] = (object)[ 'FK3' => [ 'value' => [ 'Different manual value' ] ] ];
$withEmpty = $derived;
$withEmpty['statements'] = (object)[ 'FK3' => [ 'value' => [] ] ];

$cases = [
	'wikitext matches with origin and field projection' => EntitySearch::matchAndProject( $derived, $query ) &&
		(array)$derived['statements'] === [] &&
		(array)$derived['wikitextStatements'] === [ 'FK3' => $statements['FK3'] ],
	'manual value takes precedence over wikitext' => !EntitySearch::matchAndProject( $withManual, $query ),
	'empty manual value falls back to wikitext' => EntitySearch::matchAndProject( $withEmpty, $query ),
	'localized fields and filters' => $resolution === null && $localizedQuery['fields'] === [ 'FK2', 'FK3' ] &&
		$localizedQuery['filters'] === $query['filters'],
	'localized and key filters agree' => EntitySearch::matches( $descriptions, $statements, $localizedQuery ),
	'other language' => EntitySearch::resolveFields( $englishQuery, $definitions ) === null &&
		$englishQuery['fields'] === [ 'FK2' ],
	'ambiguous field' => EntitySearch::resolveFields( $ambiguousQuery, $definitions ) ===
		[ 'error' => 'ambiguous-field', 'field' => 'Category', 'fieldKeys' => [ 'FK3', 'FK4' ] ],
	'unknown field' => EntitySearch::resolveFields( $unknownQuery, $definitions ) ===
		[ 'error' => 'unknown-field', 'field' => 'Unknown' ],
	'combination' => EntitySearch::matches( $descriptions, $statements, $query ),
	'category mismatch' => !EntitySearch::matches( $descriptions, [], $query ),
	'absent description' => !EntitySearch::matches( [], $statements, $query ),
	'no subtitle substitution' => !EntitySearch::matches(
		$descriptions, $statements, array_replace( $query, [ 'descriptionContains' => 'Kurzbeschreibung' ] )
	),
	'category only' => EntitySearch::matches(
		[], $statements, array_replace( $query, [ 'descriptionContains' => '' ] )
	),
	'description only' => EntitySearch::matches(
		$descriptions, [], array_replace( $query, [ 'filters' => [] ] )
	),
	'exact category' => !EntitySearch::matches(
		$descriptions, $statements,
		array_replace( $query, [ 'filters' => [ [ 'field' => 'FK3', 'operator' => 'equals', 'value' => 'Kategorie:SWS' ] ] ] )
	),
];
foreach ( $cases as $label => $passed ) {
	if ( !$passed ) {
		throw new RuntimeException( "Failed: $label" );
	}
}
try {
	EntitySearch::validate( array_replace( $query, [ 'limit' => 26 ] ) );
	throw new RuntimeException( 'Limit was accepted' );
} catch ( InvalidArgumentException ) {
}
echo ( count( $cases ) + 1 ) . " entity search checks passed.\n";
