<?php

declare( strict_types = 1 );

use AEWI\UserAI\ToolCatalog;

require_once __DIR__ . '/../src/ToolCatalog.php';
require_once __DIR__ . '/../src/ClassificationReader.php';

// Simulate availability of the saved-table handler independently of the MediaWiki installation.
$oldSws = json_decode( ToolCatalog::read( true ), false, 512, JSON_THROW_ON_ERROR );
if ( in_array( 'sws-read-table', array_column( $oldSws->tools, 'name' ), true ) ) {
	throw new RuntimeException( 'The table tool must require the SWS handler.' );
}
eval( 'namespace AEWI\SWS; final class SWSExtension { public static function newGetSavedSchemaTableApi() {} }' );

$withoutColumnFilters = json_decode( ToolCatalog::read( true ), false, 512, JSON_THROW_ON_ERROR );
$table = $withoutColumnFilters->tools[0];
if ( isset( $table->inputSchema->properties->columnFilters ) || count( $table->calls ) !== 1 ) {
	throw new RuntimeException( 'Older SWS installations must keep the original saved-table interface.' );
}
eval( 'namespace AEWI\SWS\Application\Queries\GetSchemaTable; final class SchemaTableOptions { public function setColumnFilters() {} }' );

if ( in_array( 'sws-read-classifications', array_column( $withoutColumnFilters->tools, 'name' ), true ) ) {
	throw new RuntimeException( 'The classification tool must require the SWS classification reader.' );
}
eval( 'namespace AEWI\SWS\EntryPoints;
	class ClassificationLookup {} class ClassificationTypeStore {} class ClassificationValue {}
	class PageClassification { public static function pair() {} }' );

$source = json_decode( file_get_contents( __DIR__ . '/../catalog/v1.json' ), false, 512, JSON_THROW_ON_ERROR );
$served = json_decode( ToolCatalog::read( true ), false, 512, JSON_THROW_ON_ERROR );
// Comparing the encoded objects preserves the distinction between {} and [].
if ( json_encode( $source, JSON_THROW_ON_ERROR ) !== json_encode( $served, JSON_THROW_ON_ERROR ) ) {
	throw new RuntimeException( 'Full catalog wire shape differs from its source.' );
}
$standaloneWire = json_decode( ToolCatalog::read( false ), false, 512, JSON_THROW_ON_ERROR );
$source->tools = array_values( array_filter( $source->tools, static fn ( object $tool ): bool => !$tool->requiresSws ) );
if ( json_encode( $source, JSON_THROW_ON_ERROR ) !== json_encode( $standaloneWire, JSON_THROW_ON_ERROR ) ) {
	throw new RuntimeException( 'Standalone catalog wire shape differs from its source.' );
}

$catalog = json_decode( ToolCatalog::read( true ), true, 512, JSON_THROW_ON_ERROR );
$standalone = json_decode( ToolCatalog::read( false ), true, 512, JSON_THROW_ON_ERROR );
$manifest = json_decode( file_get_contents( __DIR__ . '/../extension.json' ), true, 512, JSON_THROW_ON_ERROR );
$routes = $manifest['RestRoutes'];
$names = [];
foreach ( $catalog['tools'] as $tool ) {
	if ( isset( $names[$tool['name']] ) || $tool['inputSchema']['type'] !== 'object' ) {
		throw new RuntimeException( 'Invalid or duplicate tool ' . $tool['name'] );
	}
	$names[$tool['name']] = true;
	foreach ( $tool['calls'] as $call ) {
		if ( $call['transport'] !== 'rest' ) {
			continue;
		}
		$matches = array_filter( $routes, static fn ( array $route ): bool =>
			$route['path'] === $call['path'] && $route['method'] === [ $call['method'] ] &&
			$route['args'] === [ $call['operation'] ]
		);
		if ( count( $matches ) !== 1 || ( !$tool['annotations']['readOnlyHint'] && !$call['csrf'] ) ) {
			throw new RuntimeException( 'Invalid REST binding ' . $call['operation'] );
		}
	}
}
if ( count( $standalone['tools'] ) !== 5 || count( $names ) !== 23 || $catalog['version'] !== 1 ) {
	throw new RuntimeException( 'Unexpected standalone or full UAI catalog' );
}
echo "23 portable tools, 5 standalone tools, REST binding and CSRF checks passed.\n";
