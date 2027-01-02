<?php
/** Disposable wiki with Scribunto, ParserFunctions, UserAI. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) { throw new RuntimeException( 'fixture only' ); }
use AEWI\UserAI\{NativeTools,ParserProfile,ToolCatalog};
use MediaWiki\Context\RequestContext;
use MediaWiki\User\User;
use MediaWiki\Title\Title;
use MediaWiki\MediaWikiServices;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
function profileCheck( bool $value, string $label ): void {
	if ( !$value ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
$ctx = RequestContext::getMain();
$ctx->setUser( User::newFromName( 'Admin' ) );
$services = MediaWikiServices::getInstance();
$suffix = bin2hex( random_bytes( 5 ) );
$save = static function ( string $name, string $source, string $model = 'wikitext' ) use ( $ctx, $services ) {
	$title = Title::newFromText( $name );
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $ctx->getUser() );
	$updater->setContent( 'main', ContentHandler::makeContent( $source, $title, $model ) );
	$rev = $updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable parser profile test' ), 0 );
	if ( !$rev ) { throw new RuntimeException( 'Fixture save failed' ); }
	return $rev;
};
$template = 'Profile-' . $suffix;
$module = 'Profile-' . $suffix;
$page = 'UAI parser profile ' . $suffix;
$save( 'Template:' . $template, '{{{1}}} {{#expr:2+3}} {{#invoke:' . $module . '|main}}' );
$moduleRev = $save( 'Module:' . $module, 'return {main=function() return "ok" end}', 'Scribunto' );
$rev = $save( $page, str_repeat( '{{' . $template . '|Example}} ', 12 ) );
$tools = array_column( json_decode( ToolCatalog::read( false, false ), true )['tools'], null, 'name' );
profileCheck( $tools['get-page-parser-profile']['access'] === 'read', 'reader tool registered' );
$n = new NativeTools( $ctx );
foreach ( ['canonical','legacy','parsoid','links-update'] as $purpose ) {
	$r = $n->invoke( 'get-page-parser-profile', (object)[ 'title' => $page, 'purpose' => $purpose ] );
	echo json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
	profileCheck( $r['status'] === 'ok' && $r['revisionId'] === $rev->getId() && $r['purpose'] === $purpose &&
		$r['parserMatchesRequest'] && $r['pageParserCache'] === 'bypassed', "$purpose native saved revision" );
	if ( $purpose === 'legacy' ) {
		profileCheck( $r['parser'] === 'legacy' && $r['metrics']['preprocessorNodes']['used'] > 0 &&
			$r['metrics']['postExpandIncludeSize']['used'] > 0 && $r['metrics']['postExpandIncludeSize']['limit'] > 0 &&
			$r['metrics']['wallTime']['used'] !== null && $r['functionTimingProfile']['status'] === 'available',
			'legacy populated native limits and function profile' );
	}
	// The fixture standalone engine may omit native resource measurements on macOS.
	if ( $purpose === 'legacy' ) {
		$options = $services->getWikiPageFactory()->newFromID( $rev->getPageId() )->makeParserOptions( 'canonical' );
		$options->setUseParsoid( false );
		$nativeOutput = $services->getParserOutputAccess()->getParserOutput(
			$services->getWikiPageFactory()->newFromID( $rev->getPageId() ), $options, $rev,
			[ \MediaWiki\Page\ParserOutputAccess::OPT_NO_CACHE => true ] )->getValue();
		$report = $nativeOutput->getLimitReportData();
		profileCheck( $r['metrics']['postExpandIncludeSize']['used'] === $report['limitreport-postexpandincludesize'][0] &&
			$r['metrics']['postExpandIncludeSize']['limit'] === $report['limitreport-postexpandincludesize'][1] &&
			( $r['metrics']['luaTime']['used'] !== null ) === isset( $report['scribunto-limitreport-timeusage'] ),
			'profile matches native expansion data and Lua availability' );
	}
	if ( $purpose === 'parsoid' ) { profileCheck( $r['parser'] === 'parsoid', 'actual Parsoid' ); }
	if ( $purpose === 'links-update' ) {
		$configured = $services->getMainConfig()->get( 'UseParsoidLinksUpdate' );
		if ( $configured !== null ) { profileCheck( $r['parser'] === ( $configured ? 'parsoid' : 'legacy' ), 'configured link parser' ); }
	}
	foreach ( $r['missingMetrics'] as $key ) {
		profileCheck( $r['metrics'][$key]['used'] === null && $r['metrics'][$key]['status'] === 'unavailable', "$purpose missing $key not zero" );
	}
}
$r = $n->invoke( 'get-page-parser-profile', (object)[ 'title' => 'Module:' . $module ] );
profileCheck( $r->status === 'unsupported-content-model' && $r->revisionId === $moduleRev->getId(), 'non-wikitext distinguished' );
$r = $n->invoke( 'get-page-parser-profile', (object)[ 'title' => $page . ' missing' ] );
profileCheck( $r->status === 'missing', 'missing page distinguished' );
foreach ( [ ['text'=>'{{#expr:1+3}}'], ['purpose'=>'unknown'] ] as $invalid ) {
	try { $n->invoke( 'get-page-parser-profile', (object)( ['title'=>$page] + $invalid ) ); throw new LogicException( 'invalid input accepted' ); }
	catch ( InvalidArgumentException $expected ) { profileCheck( true, 'invalid input rejected' ); }
}
$r = ParserProfile::normalize( [ 'limitreport-postexpandincludesize' => [ '200', 100 ], 'limitreport-ppvisitednodes'=>[0,100],
	'limitreport-revisionsize'=>[-1,100], 'scribunto-limitreport-timeusage'=>['0.5',10], 'scribunto-limitreport-logs'=>'private',
	'limitreport-timingprofile'=>['example',str_repeat('x',1025)] ] );
profileCheck( $r['metrics']['postExpandIncludeSize']['utilizationPercent'] === 200.0 && $r['metrics']['preprocessorNodes']['used'] === 0 &&
	$r['metrics']['revisionSize']['used'] === null && $r['metrics']['luaTime']['utilizationPercent'] === 5.0 &&
	$r['functionTimingProfile']['truncated'] && !str_contains( json_encode( $r ), 'private' ), 'native formats, zeros, unavailable sentinel, over-limit, bounded profile and no Lua logs' );
