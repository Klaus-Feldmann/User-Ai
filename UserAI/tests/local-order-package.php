<?php
// Disposable MW only. Test identity is injected into the engine; never run on production.
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable test fixture only' );
}
use AEWI\UserAI\ConnectionGate;
use AEWI\UserAI\ConnectionStore;
use AEWI\UserAI\NativeTools;
use AEWI\UserAI\OrderEngine;
use AEWI\UserAI\OrderReviewStore;
use AEWI\UserAI\OrderControl;
use MediaWiki\MediaWikiServices;
$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
$lb = MediaWikiServices::getInstance()->getDBLoadBalancerFactory();
$ctx = new \MediaWiki\Context\DerivativeContext( \MediaWiki\Context\RequestContext::getMain() );
$ctx->setUser( \MediaWiki\User\User::newFromName( 'Admin' ) );
$ctx->setRequest( new \MediaWiki\Request\DerivativeRequest( $ctx->getRequest(), [], true ) );
$actor = random_int( 1000000, 9000000 );
$owner = $actor + 1;
$store = new OrderReviewStore( $db );
$connectionStore = new ConnectionStore( $db );
$connection = $connectionStore->create( $owner, $actor, [
	'consumer' => str_repeat( 'a', 32 ), 'bearer' => str_repeat( 'b', 64 ), 'name' => 'Disposable fixture',
] );
$connectionStore->change( $connectionStore->get( $connection['id'] ), ConnectionStore::ACTIVE, time() + 3600 );
$native = new NativeTools( $ctx );
$rc = new ReflectionClass( OrderEngine::class );
$e = $rc->newInstanceWithoutConstructor();
foreach ( [
	'ctx' => $ctx, 'db' => $db, 'actor' => $actor, 'owner' => $owner, 'reviews' => $store,
	'connection' => $connectionStore->get( $connection['id'] ), 'native' => $native,
] as $name => $value ) { $rc->getProperty( $name )->setValue( $e, $value ); }
function pkgcheck( $ok, $label ) {
	if ( !$ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function pkgApprove( $store, $r ) {
	pkgcheck( $store->decide( $store->find( basename( $r['approvalUrl'] ) ), 'approved', '' ), 'owner approval stored' );
}
// Direct invariants: native normalization only, never arbitrary whitespace or code changes.
$compare = $rc->getMethod( 'sameSource' );
foreach ( [ 'wikitext', 'javascript', 'css', 'sanitized-css', 'Scribunto' ] as $model ) {
    pkgcheck( $compare->invoke( null, $model, "a\r\nb \t\n", "a\nb" ), "$model accepts native normalization" );
    pkgcheck( !$compare->invoke( null, $model, "a b\n", "ab" ), "$model rejects interior change" );
    pkgcheck( !$compare->invoke( null, $model, "a\n", " a" ), "$model rejects leading change" );
    pkgcheck( !$compare->invoke( null, $model, "a", "a\n" ), "$model rejects unexpected added newline" );
}
$prefix = 'UAI-Package-' . $actor . '-';
$titles = array_map( fn ($n) => $prefix . $n, range(1,5) );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Create disposable pages' ] );
$id = $r['orderId'];
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 2 ] );
pkgcheck( $p['state'] === 'draft' && $p['processedInPackage'] === 0, 'unapproved draft package cannot write' );
pkgApprove( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => array_map(
	fn ($title) => (object)[ 'action' => 'create', 'title' => $title, 'source' => 'Source ' . $title . "\r\nSecond line \t\n", 'summary' => 'Fixture' ],
	$titles ) ] );
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 2 ] );
pkgcheck( $p['state'] === 'approval' && $p['processedInPackage'] === 0, 'concrete plan needs separate approval' );
pkgApprove( $store, $r );
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 2 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
pkgcheck( $p['state'] === 'ready' && $p['next'] === 2 && $p['confirmedTotal'] === 2 && $p['processedInPackage'] === 2, 'two committed writes in one call' );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 2 ] );
pkgcheck( $p['state'] === 'ready' && $p['next'] === 2 && $p['processedInPackage'] === 0, 'stale package index cannot write' );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 2, 'limit' => 100 ] );
pkgcheck( $p['state'] === 'report' && $p['next'] === 5 && $p['confirmedTotal'] === 5 && $p['processedInPackage'] === 3, 'second package completes approved plan' );
$read = $native->invoke( 'get-pages', (object)[ 'titles' => array_merge( $titles, [ $prefix . 'missing' ] ) ] );
pkgcheck( $read['returned'] === 5 && $read['items'][5]['status'] === 'unavailable', 'batch current revisions, explicit missing' );
foreach ( $read['items'] as $i => $item ) {
	if ( $i < 5 ) { pkgcheck( $item['status'] === 'ok' && $item['source'] === 'Source ' . $titles[$i] . "\nSecond line" && $item['revisionId'] > 0, 'exact content readback ' . $i ); }
}
$ids = array_column( array_slice( $read['items'], 0, 5 ), 'pageId' );
$byId = $native->invoke( 'get-pages', (object)[ 'pageIds' => $ids, 'metadataOnly' => true ] );
pkgcheck( $byId['returned'] === 5 && !isset( $byId['items'][0]['source'] ), 'batch by ID without source' );
$list = $native->invoke( 'list-pages', (object)[ 'namespace' => 0, 'prefix' => $prefix, 'limit' => 500 ] );
pkgcheck( count( $list['data']->allpages ) === 5 && $list['nextCursor'] === null, 'native prefix and 500 limit' );
pkgApprove( $store, $p );
$r = $e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
pkgcheck( $r['state'] === 'closed' && count( $r['results'] ) === 5, 'report closed and full audit retained' );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Update disposable pages' ] );
$id = $r['orderId'];
pkgApprove( $store, $r );
$changes = [];
for ( $i = 0; $i < 3; $i++ ) {
	$changes[] = (object)[ 'action' => 'update', 'title' => $titles[$i], 'source' => "Updated\n", 'summary' => 'Fixture',
		'baseRevisionId' => $read['items'][$i]['revisionId'] ];
}
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => $changes ] );
pkgApprove( $store, $r );
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 1 ] );
pkgcheck( $p['state'] === 'ready' && $p['next'] === 1 && $p['confirmedTotal'] === 1, 'one update confirmed with base revision' );
( new OrderControl( $db ) )->stop( $owner, $actor, $id );
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 1, 'limit' => 100 ] );
pkgcheck( $p['state'] === 'stopped' && $p['next'] === 1 && $p['processedInPackage'] === 0, 'owner stop between packages prevents further writes' );
$read2 = $native->invoke( 'get-pages', (object)[ 'pageIds' => $ids ] );
pkgcheck( $read2['items'][0]['source'] === 'Updated' && $read2['items'][1]['source'] === 'Source ' . $titles[1] . "\nSecond line", 'no unapproved subsequent write' );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Revision conflict test' ] );
$id = $r['orderId'];
pkgApprove( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => [
	(object)[ 'action' => 'update', 'title' => $titles[1], 'source' => 'Must not overwrite',
		'summary' => 'Fixture', 'baseRevisionId' => $read2['items'][1]['revisionId'] ],
	(object)[ 'action' => 'update', 'title' => $titles[2], 'source' => 'Must not write',
		'summary' => 'Fixture', 'baseRevisionId' => $read2['items'][2]['revisionId'] ],
] ] );
pkgApprove( $store, $r );
// Simulate an independent human edit after approval, with the local Admin identity.
$token = $ctx->getRequest()->getSession()->getToken()->toString();
$human = $native->api( [ 'action' => 'edit', 'title' => $titles[1], 'text' => 'Human edit',
	'token' => $token, 'summary' => 'Independent edit', 'assert' => 'user' ], true );
pkgcheck( $human->edit->result === 'Success', 'independent post-approval edit' );
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
pkgcheck( $p['state'] === 'report' && $p['next'] === 2 && $p['confirmedTotal'] === 1 &&
	$p['results'][0]['status'] === 'skipped' && $p['results'][0]['continueAllowed'] === true,
	'stale revision skipped; next independent edit confirmed' );
$retry = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
pkgcheck( $retry['processedInPackage'] === 0, 'consumed failed record cannot be replayed' );
$read3 = $native->invoke( 'get-pages', (object)[ 'pageIds' => $ids ] );
pkgcheck( $read3['items'][1]['source'] === 'Human edit' && $read3['items'][2]['source'] === 'Must not write',
	'concurrent edit untouched and next approved page written' );
pkgApprove( $store, $p );
$e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$lb->commitPrimaryChanges( __METHOD__ );

// Native signature PST is confirmed, but only with the exact native output.
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Readback discrepancy fixture' ] );
$id = $r['orderId']; pkgApprove( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => [
	(object)[ 'action' => 'create', 'title' => $prefix . 'pst', 'source' => '~~~~', 'summary' => 'PST fixture' ],
	(object)[ 'action' => 'create', 'title' => $prefix . 'after-pst', 'source' => 'Independent', 'summary' => 'Fixture' ],
] ] );
pkgApprove( $store, $r ); $lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
pkgcheck( $p['state'] === 'report' && $p['confirmedTotal'] === 2 && $p['exceptionTotal'] === 0 &&
	$p['results'][0]['status'] === 'confirmed' && $p['results'][0]['nativePreSaveTransform'] === 'signature' &&
	$p['results'][1]['status'] === 'confirmed', 'native signature readback confirmed and next page processed' );
pkgApprove( $store, $p ); $e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$lb->commitPrimaryChanges( __METHOD__ );

$signatureCheck = $rc->getMethod( 'sameSignaturePst' );
$pstTitle = \MediaWiki\Title\Title::newFromText( $prefix . 'pst' );
$pstRead = $native->invoke( 'get-page', (object)[ 'title' => $prefix . 'pst' ] );
$pstRv = $pstRead->revisions[0];
$pstSource = $pstRv->slots->main->content ?? $pstRv->slots->main->{'*'};
pkgcheck( !$signatureCheck->invoke( $e, $pstTitle, '~~~~', $pstSource . ' altered', $pstRv->timestamp ), 'signature PST rejects unrelated edit' );
pkgcheck( !$signatureCheck->invoke( $e, $pstTitle, 'plain text', $pstSource, $pstRv->timestamp ), 'signature PST rejects non-signature input' );
