<?php
/** Disposable MediaWiki fixture only; exercises the authoritative PP policy. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) { throw new RuntimeException( 'fixture only' ); }

use AEWI\UserAI\NativeTools;
use AEWI\UserAI\ToolCatalog;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Content\JsonContent;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Extension\ParserProbe\CategoryPolicy;
use MediaWiki\Extension\ParserProbe\ProbeFunctions;
use MediaWiki\User\User;

$ctx = RequestContext::getMain();
$ctx->setUser( User::newFromName( 'Admin' ) );
$s = MediaWikiServices::getInstance();
$n = new NativeTools( $ctx );
$names = array_column( json_decode( ToolCatalog::read( false, false ), true )['tools'], null, 'name' );
$check = static function ( bool $ok, string $msg ): void {
	if ( !$ok ) { throw new RuntimeException( $msg ); }
	echo "PASS $msg\n";
};
$check( ($names['pprobe-get-configuration']['access'] ?? '') === 'read', 'reader catalog' );
$policy = $s->getService( 'ParserProbe.CategoryPolicy' );
$r = $n->invoke( 'pprobe-get-configuration', (object)[] );
$check( $r['source'] === 'legacy' && $r['valid'] && $r['policy'] === $policy->read()['policy'], 'legacy effective configuration' );
$check( array_column( $r['functions'], 'trackingKey' ) === ProbeFunctions::trackingKeys(), 'all current function keys' );
$check( count( $r['functions'][0]['categories'] ) > 0 && $r['functions'][0]['message']['url'] !== '', 'linked function categories and messages' );
$save = static function ( array $data ) use ( $ctx, $s ) {
	$up = $s->getWikiPageFactory()->newFromTitle( CategoryPolicy::title() )->newPageUpdater( $ctx->getUser() );
	$up->setContent( 'main', new JsonContent( json_encode( $data, JSON_THROW_ON_ERROR ) ) );
	$rev = $up->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable ParserProbe configuration test' ), 0 );
	if ( !$rev ) { throw new RuntimeException( 'Fixture save failed: ' . $up->getStatus() ); }
	return $rev;
};
$data = [
	'allowedCategories' => [ 'New fixture category' ],
	'allowedTrackingKeys' => [ 'nonnumeric-formatnum', 'fixture-unknown-key' ],
	'defaultTrackingKeys' => [ 'nonnumeric-formatnum' ],
];
$rev = $save( $data );
$r = $n->invoke( 'pprobe-get-configuration', (object)[] );
$check( $r['source'] === 'wiki' && $r['valid'] && $r['revisionId'] === $rev->getId() &&
	$r['policy']['allowedCategories'] === ['New_fixture_category'], 'wiki policy replaces legacy, exact revision' );
$check( $r['policy'] === $policy->read()['policy'] &&
	$r['policy']['defaultTrackingKeys'] === ['nonnumeric-formatnum'] &&
	$r['unregisteredAllowedTrackingKeys'] === ['fixture-unknown-key'] &&
	$r['allowedNativeTrackingCategories'][0]['trackingKey'] === 'nonnumeric-formatnum', 'native mappings and defaults' );
$check( $n->invoke( 'pprobe-get-configuration', (object)[] ) === $r, 'repeat read unchanged' );
try {
	$n->invoke( 'pprobe-get-configuration', (object)['write'=>true] );
	throw new LogicException( 'Unexpected argument accepted' );
} catch ( InvalidArgumentException ) { echo "PASS arbitrary parameters rejected\n"; }
$data['defaultTrackingKeys'] = ['not-allowed'];
// PP may prevent invalid writes itself; the valid-policy behavior was tested above.
try { $invalid = $save( $data ); } catch ( RuntimeException $e ) { $invalid = null; }
if ( $invalid ) {
	$r = $n->invoke( 'pprobe-get-configuration', (object)[] );
	$check( $r['status'] === 'invalid' && !$r['valid'] && !$r['policy']['allowedCategories'], 'invalid policy fails closed' );
} else { echo "PASS invalid policy write rejected by ParserProbe\n"; }
