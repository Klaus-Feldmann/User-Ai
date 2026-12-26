<?php
declare( strict_types = 1 );
require_once __DIR__ . '/../src/NativeTools.php';
use AEWI\UserAI\NativeTools;
function check( bool $ok, string $msg ): void {
	if ( !$ok ) { throw new RuntimeException( $msg ); }
	echo "PASS $msg\n";
}
$p = NativeTools::readablePageProperties( (object)[ 'pageprops' => (object)[
	'templatedata' => gzencode( '{"params":{}}' ),
	'other-binary' => "\xff\x00",
	'other-control' => "a\x01z",
	'shortdesc' => 'Einheitliche Literaturangabe – α',
	'empty' => '',
	'multiline' => "a\nb\tc",
] ] );
check( count( $p->omittedPageProperties ) === 3, 'all binary and internal properties explicitly omitted' );
check( $p->omittedPageProperties[0]['tool'] === 'get-template-data', 'TemplateData reader indicated' );
check( $p->pageprops->shortdesc === 'Einheitliche Literaturangabe – α', 'Unicode text retained' );
check( $p->pageprops->empty === '' && $p->pageprops->multiline === "a\nb\tc", 'normal values retained' );
check( json_encode( $p, JSON_THROW_ON_ERROR ) !== '', 'valid JSON' );
$p = NativeTools::readablePageProperties( (object)[ 'pageprops' => (object)[ 'templatedata' => '{"params":{}}' ] ] );
check( count( (array)$p->pageprops ) === 0 && count( $p->omittedPageProperties ) === 1, 'plain SQLite TemplateData also uses dedicated reader' );
$p = NativeTools::readablePageProperties( (object)[ 'pageprops' => (object)[ 'shortdesc' => 'Test' ] ] );
check( !isset( $p->omittedPageProperties ), 'normal filtered response unchanged' );
