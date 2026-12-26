<?php
/** Generate the GitHub overview exclusively from the versioned registry. */
declare( strict_types = 1 );
$root = dirname( __DIR__ );
$catalog = json_decode( file_get_contents( "$root/catalog/v1.json" ), true, 512, JSON_THROW_ON_ERROR );
$version = json_decode( file_get_contents( "$root/extension.json" ), true, 512, JSON_THROW_ON_ERROR )['version'];
$lines = [ "# UserAI – tools ($version)", '', 'Generated from [catalog/v1.json](catalog/v1.json).',
	'The installed wiki and the authenticated MCP catalog show only tools whose prerequisites are available.',
	'Order tools require the MediaWiki group uai-editor. Native permissions, OAuth and order approvals still apply.',
	'', '| Tool | Area | Description | Access | Prerequisites |', '|---|---|---|---|---|' ];
foreach ( $catalog['tools'] as $t ) {
	$req = [];
	if ( !empty( $t['requiresSws'] ) ) { $req[] = 'SWS'; }
	if ( !empty( $t['requiresExtension'] ) ) { $req[] = $t['requiresExtension']; }
	if ( !empty( $t['requiresApiModule'] ) ) { $req[] = 'action=' . $t['requiresApiModule']; }
	if ( !empty( $t['requiresClassifications'] ) ) { $req[] = 'classification provider'; }
	if ( !empty( $t['requiresBackend'] ) ) { $req[] = $t['requiresBackend']; }
	if ( !empty( $t['requiresSwsFactory'] ) ) { $req[] = 'supported SWS API'; }
	$columns = [ "`{$t['name']}`", $t['area'], $t['description'], $t['access'] === 'editor' ? '`uai-editor`' : 'OAuth / UAI',
		$req ? implode( ', ', array_unique( $req ) ) : 'MediaWiki + UAI' ];
	$lines[] = '| ' . implode( ' | ', array_map( static fn ( $v ) => str_replace( [ '|', "\n" ], [ '\\|', ' ' ], $v ), $columns ) ) . ' |';
}
file_put_contents( "$root/TOOLS.md", implode( "\n", $lines ) . "\n" );
