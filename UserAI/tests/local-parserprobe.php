<?php
/** Requires an isolated wiki with OAuth, UserAI, ParserProbe alpha.2 or newer, ParserFunctions. */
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
if ( ( $r['categoryObservationVersion'] ?? 0 ) === 2 ) {
    $a = 'Wikipedia:Vorlagenfehler/Vorlage:Webarchiv/Archiv-URL/Alle';
    $b = 'Wikipedia:Vorlagenfehler/Vorlage:Webarchiv/Archiv-URL/pandora.nla.gov.au';
    $save = static function ( Title $t, string $w ) use ( $s, $user ) {
        $updater = $s->getWikiPageFactory()->newFromTitle( $t )->newPageUpdater( $user );
        $updater->setContent( 'main', ContentHandler::makeContent( $w, $t, 'wikitext' ) );
        $saved = $updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable ParserProbe category test' ), 0 );
        if ( !$saved ) { throw new RuntimeException( 'Fixture save failed' ); }
        return $saved;
    };
    $suffix = bin2hex( random_bytes( 5 ) );
    $template = Title::newFromText( 'Template:PP-Webarchiv-' . $suffix );
    $doc = Title::newFromText( 'Template:PP-Documentation-' . $suffix );
    $host = Title::newFromText( 'PP-Transclusion-' . $suffix );
    // Same generic categorization branch and a representative example; no network request.
    $save( $template, '[{{{Archivlink}}} {{{Linktext}}}]{{#if:{{{nokat|}}}||[[Category:' . $a . ']][[Category:' . $b . ']]}}' );
    $call = '{{' . $template->getText() . '|Archivlink=http://pandora.nla.gov.au/pan/11299/20030329-0000/www.undercover.com.au/urobliviacarelessones.html|Linktext=The Undercover Review}}';
    $save( $doc, '<pprobe-testoutput expect-tracking="" expect-category="' . $a . ',' . $b . '">' . $call . '</pprobe-testoutput>' );
    $hostRev = $save( $host, '{{' . $doc->getText() . '}}[[Category:Probe unrelated]]' );
    $result = $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $host->getPrefixedText() ] );
    $p = $result['results'][0] ?? [];
    if ( $result['revisionId'] !== $hostRev->getId() || $result['categoryObservationVersion'] !== 2 ||
        !$result['complete'] || ($p['expectedExplicitCategories'] ?? []) !== [$a,$b] ||
        ($p['missingExpectedExplicitCategories'] ?? null) !== [] ||
        array_diff( [$a,$b], $p['suppressedCategories'] ?? [] ) ||
        !str_contains( $p['output'] ?? '', 'The Undercover Review' ) ) {
        throw new RuntimeException( 'Incorrect transcluded explicit-category observations: ' . json_encode($result) );
    }
    foreach ( ['canonical','links-update'] as $purpose ) {
        $diagnostic = $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $host->getPrefixedText(), 'purpose' => $purpose ] );
        if ( $diagnostic['purpose'] !== $purpose || !$diagnostic['storedStateMatchesRevision'] ||
            !$diagnostic['pageLinksUpdated'] || !$diagnostic['finalCategoriesComplete'] ||
            $diagnostic['finalCategoryNames'] !== ['Probe_unrelated'] || $diagnostic['finalCategoryCount'] !== 1 ) {
            throw new RuntimeException( 'Incorrect final link diagnostic: '.json_encode($diagnostic) );
        }
        if ( $purpose === 'links-update' ) {
            $expectedParser = $s->getMainConfig()->get('UseParsoidLinksUpdate');
            if ($expectedParser !== null && $diagnostic['parser'] !== ($expectedParser ? 'parsoid' : 'legacy')) {
                throw new RuntimeException('Incorrect link-update parser');
            }
        }
        echo "PASS $purpose final categories, primary revision/timestamp and configured parser\n";
    }
    foreach ( [ $s->getParserFactory(), $s->getParsoidParserFactory() ] as $factory ) {
        $output = $factory->create()->parse( '{{' . $doc->getText() . '}}[[Category:Probe unrelated]]', $host, \MediaWiki\Parser\ParserOptions::newFromAnon() );
        if ( $output->getCategoryNames() !== ['Probe_unrelated'] ) {
            throw new RuntimeException( 'Unexpected category propagation' );
        }
        $real = $factory->create()->parse( $call, $host, \MediaWiki\Parser\ParserOptions::newFromAnon() );
        if ( array_diff( [$a,$b], $real->getCategoryNames() ) ) { throw new RuntimeException( 'Real categorization lost' ); }
    }
    echo "PASS explicit category UAI metadata, actual transclusion, ordinary use still categorized (both parsers)\n";
} elseif ( $r['categoryObservationVersion'] !== 1 ) {
    throw new RuntimeException( 'Unrecognized category observation version' );
}
$r = $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $title->getPrefixedText() . '-missing' ] );
if ( $r->status !== 'missing' ) { throw new RuntimeException( 'Missing page not distinguished' ); }
try {
    $n->invoke( 'pprobe-get-page-tests', (object)[ 'title' => $title->getPrefixedText(), 'text' => '{{#expr:1+3}}' ] );
    throw new LogicException( 'Arbitrary wikitext accepted' );
} catch ( InvalidArgumentException $expected ) { echo "PASS native reader, saved revision, missing page, arbitrary input rejected\n"; }
