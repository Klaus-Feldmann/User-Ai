<?php
/** Requires an isolated wiki with OAuth, UserAI, ParserProbe alpha.2, ParserFunctions. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) { throw new RuntimeException( 'fixture only' ); }
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
use AEWI\UserAI\NativeTools;
use AEWI\UserAI\ToolCatalog;
$ctx = RequestContext::getMain();
$user = $ctx->getUser();
if ( !$user->isRegistered() ) { throw new RuntimeException( 'Use a registered fixture account' ); }
$s = MediaWikiServices::getInstance();
$title = Title::newFromText( 'ParserProbe-UAI-' . bin2hex( random_bytes( 6 ) ) );
$up = $s->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
$up->setContent( 'main', ContentHandler::makeContent( '<pprobe-testoutput>{{formatnum:54321m}}</pprobe-testoutput> <pprobe-test expect="10">{{#expr:5+5}}</pprobe-test>', $title, 'wikitext' ) );
$rev = $up->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable ParserProbe UAI test' ), 0 );
if ( !$rev ) { throw new RuntimeException( 'Fixture save failed' ); }
$tools = array_column( json_decode( ToolCatalog::read( false, false ), true )['tools'], null, 'name' );
if ( !isset( $tools['pprobe-get-page-tests'] ) || $tools['pprobe-get-page-tests']['access'] !== 'read' ) { throw new RuntimeException( 'Missing reader catalog tool' ); }
$n = new NativeTools( $ctx );
$r = $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $title->getPrefixedText() ] );
if ( $r['revisionId'] !== $rev->getId() || $r['probeObservations'] !== 2 || !$r['complete'] || !in_array( 'passed', array_column( $r['results'], 'status' ), true ) ) { throw new RuntimeException( 'Incorrect probe observations' ); }
$r = $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $title->getPrefixedText() . '-missing' ] );
if ( $r->status !== 'missing' ) { throw new RuntimeException( 'Missing page not distinguished' ); }
try {
    $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $title->getPrefixedText(), 'text' => '{{#expr:1+3}}' ] );
    throw new LogicException( 'Arbitrary wikitext accepted' );
} catch ( InvalidArgumentException $expected ) { echo "PASS native reader, saved revision, missing page, arbitrary input rejected\n"; }
