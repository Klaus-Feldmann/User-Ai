<?php
// Only a disposable database. Do not execute against any production wiki.
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable test fixture only' );
}
use AEWI\UserAI\ConnectionStore;
use AEWI\UserAI\NativeTools;
use AEWI\UserAI\OrderEngine;
use AEWI\UserAI\OrderReviewStore;
use AEWI\UserAI\RefreshPageLinks;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

$services = MediaWikiServices::getInstance();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
$lb = $services->getDBLoadBalancerFactory();
if ( $db->getDBname() !== 'uai_refresh_fixture' ) { throw new RuntimeException( 'Wrong fixture DB' ); }
$ctx = new \MediaWiki\Context\DerivativeContext( \MediaWiki\Context\RequestContext::getMain() );
$ctx->setUser( \MediaWiki\User\User::newFromName( 'Admin' ) );
$services->getUserGroupManager()->addUserToGroup( $ctx->getUser(), 'uai-editor' );
$ctx->setRequest( new \MediaWiki\Request\DerivativeRequest( $ctx->getRequest(), [], true ) );
$native = new NativeTools( $ctx );
$actor = random_int( 1000000, 9000000 );
$owner = $actor + 1;
$store = new OrderReviewStore( $db );
$connectionStore = new ConnectionStore( $db );
$connection = $connectionStore->create( $owner, $actor, [
	'consumer' => str_repeat( 'a', 32 ), 'bearer' => str_repeat( 'b', 64 ), 'name' => 'Disposable fixture',
] );
$connectionStore->change( $connectionStore->get( $connection['id'] ), ConnectionStore::ACTIVE, time() + 3600 );
$rc = new ReflectionClass( OrderEngine::class );
$e = $rc->newInstanceWithoutConstructor();
foreach ( [
	'ctx' => $ctx, 'db' => $db, 'actor' => $actor, 'owner' => $owner, 'reviews' => $store,
	'connection' => $connectionStore->get( $connection['id'] ), 'native' => $native,
] as $name => $value ) { $rc->getProperty( $name )->setValue( $e, $value ); }

function checkRefresh( $ok, $label ) {
	if ( !$ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function approveRefresh( $store, $r ) {
	checkRefresh( $store->decide( $store->find( basename( $r['approvalUrl'] ) ), 'approved', '' ), 'owner approval stored' );
}
$flush = static function () use ( $lb ) {
	$lb->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$lb->commitPrimaryChanges( __METHOD__ );
};
$edit = static function ( $title, $source, $model = 'wikitext' ) use ( $native, $ctx, $flush ) {
	$r = $native->api( [ 'action' => 'edit', 'title' => $title, 'text' => $source, 'contentmodel' => $model,
		'token' => $ctx->getRequest()->getSession()->getToken()->toString(), 'summary' => 'Disposable fixture', 'assert' => 'user' ], true );
	checkRefresh( ($r->edit->result ?? '') === 'Success', 'native fixture edit: ' . $title );
	$flush();
};
$prefix = 'UAI-refresh-' . $actor;
$template = 'Template:' . $prefix;
$titles = [ $prefix . '-main', 'Help:' . $prefix . '-help', 'MediaWiki:' . $prefix . '.json' ];
$old = 'Category:' . $prefix . '-old';
$new = 'Category:' . $prefix . '-new';
$hasClass = class_exists( \MediaWiki\Extension\Class\AssignmentStore::class );
$classOld = $prefix . '-class-old';
$classNew = $prefix . '-class-new';
$classLink = static fn ( $key ) => $hasClass ? '[[Einordnung:' . $key . ']]' : '';
$classState = static function ( $title ) use ( $db ) {
	$state = RefreshPageLinks::pageState( Title::newFromText( $title ) );
	return $db->newSelectQueryBuilder()->select( 'cla_to' )->from( 'class_assignments' )
		->where( [ 'cla_from' => $state['pageId'] ] )->caller( __METHOD__ )->fetchFieldValues();
};
$edit( $template, '[[' . $old . ']]' . $classLink( $classOld ) );
$edit( $titles[0], '{{' . $prefix . '}}' );
$edit( $titles[1], '{{' . $prefix . '}}' );
$edit( $titles[2], '{"probe":true}', 'json' );
$cat = static fn ( $title ) => $native->invoke( 'get-page-facts', (object)[ 'titles' => [$title] ] )['pages'][0]['categories'];
checkRefresh( in_array( $old, $cat( $titles[0] ), true ) && in_array( $old, $cat( $titles[1] ), true ), 'initial native categories stored' );
if ( $hasClass ) {
	checkRefresh( in_array( $classOld, $classState( $titles[0] ), true ), 'initial native Class assignment' );
}
$edit( $template, '[[' . $new . ']]' . $classLink( $classNew ) );
checkRefresh( in_array( $old, $cat( $titles[0] ), true ) && in_array( $old, $cat( $titles[1] ), true ), 'stale categories from template change while jobs wait' );
$items = array_map( static function ( $title ) {
	$s = RefreshPageLinks::pageState( Title::newFromText( $title ) );
	return (object)[ 'action' => 'refresh-page-links', 'title' => $title, 'pageId' => $s['pageId'],
		'baseRevisionId' => $s['revisionId'], 'summary' => 'Refresh fixture' ];
}, $titles );
$catalog = json_decode( file_get_contents( __DIR__ . '/../catalog/v1.json' ) );
$submit = current( array_filter( $catalog->tools, static fn ( $t ) => $t->name === 'order-submit' ) );
NativeTools::validate( $submit->inputSchema, (object)[ 'orderId' => 1, 'changes' => $items ] );
NativeTools::validate( $submit->inputSchema, (object)[ 'orderId' => 1, 'changes' => [
	(object)[ 'action' => 'create', 'title' => 'Fixture create', 'source' => 'Text', 'summary' => '' ],
	(object)[ 'action' => 'update', 'title' => 'Fixture update', 'source' => 'Text', 'summary' => '', 'baseRevisionId' => 1 ],
] ] );
checkRefresh( true, 'existing content operation schemas remain valid' );
$bad = clone $items[0]; $bad->source = 'No editing';
try { NativeTools::validate( $submit->inputSchema, (object)[ 'orderId' => 1, 'changes' => [$bad] ] ); $rejected=false; }
catch ( InvalidArgumentException $x ) { $rejected=true; }
checkRefresh( $rejected, 'schema rejects content on maintenance action' );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Refresh three fixture pages' ] );
$id = $r['orderId'];
$flush();
$p = $e->invoke( 'refresh-page-links', (object)[ 'orderId' => $id, 'expectedNext' => 0 ] );
checkRefresh( $p['processedInPackage'] === 0, 'unapproved draft cannot refresh' );
approveRefresh( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => $items ] );
$flush();
$p = $e->invoke( 'refresh-page-links', (object)[ 'orderId' => $id, 'expectedNext' => 0 ] );
checkRefresh( $p['state'] === 'approval' && $p['processedInPackage'] === 0, 'separate immutable maintenance approval required' );
approveRefresh( $store, $r );
$flush();
$p = $e->invoke( 'refresh-page-links', (object)[ 'orderId' => $id, 'expectedNext' => 0 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
checkRefresh( $p['state'] === 'ready' && $p['next'] === 1 && $p['confirmedTotal'] === 1 &&
	$p['results'][0]['nativeLinkUpdateObserved'] === true, 'single operation verified with native hook' );
checkRefresh( in_array( $old, $p['results'][0]['categoryChanges']['removed'], true ) &&
	in_array( $new, $p['results'][0]['categoryChanges']['added'], true ), 'stored category difference accurately observed' );
checkRefresh( in_array( $old, $cat( $titles[1] ), true ), 'unselected dependent page stays unchanged' );
if ( $hasClass ) {
	checkRefresh( $classState( $titles[0] ) === [$classNew] &&
		$classState( $titles[1] ) === [$classOld], 'Class refreshes only selected page assignments' );
}
$p = $e->invoke( 'refresh-page-links', (object)[ 'orderId' => $id, 'expectedNext' => 0 ] );
checkRefresh( $p['processedInPackage'] === 0 && $p['next'] === 1, 'stale expectedNext prevented replay' );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 1, 'limit' => 100 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
checkRefresh( $p['state'] === 'report' && $p['confirmedTotal'] === 3 && $p['processedInPackage'] === 2, 'package refresh across namespaces and content models' );
foreach ( $items as $item ) {
	$s = RefreshPageLinks::pageState( Title::newFromText( $item->title ) );
	checkRefresh( $s['revisionId'] === $item->baseRevisionId, 'no new revision: ' . $item->title );
}
approveRefresh( $store, $p );
$e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Revision conflict test' ] );
$id = $r['orderId'];
approveRefresh( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => [$items[0], $items[1]] ] );
approveRefresh( $store, $r );
$edit( $titles[0], 'Independent human content' );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
checkRefresh( $p['state'] === 'report' && $p['next'] === 2 && $p['confirmedTotal'] === 1 &&
	$p['results'][0]['maintenanceStatus'] === 'not-requested' && $p['results'][0]['status'] === 'skipped', 'changed approved revision skipped; next page refreshed' );
checkRefresh( RefreshPageLinks::categoryDiff( null, [] )['complete'] === false, 'bounded snapshot absence not interpreted as empty' );
if ( $hasClass ) { checkRefresh( $classState( $titles[1] ) === [$classNew], 'Class assignment corrected in package' ); }

// Model an extension deferring the actual LinksUpdate. Native acknowledgement is not proof.
$e->invoke( 'order-stop', (object)[ 'orderId' => $id ] );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Missing completion evidence' ] );
$id = $r['orderId'];
approveRefresh( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => [ $items[1], $items[2] ] ] );
approveRefresh( $store, $r );
$suppress = true;
$services->getHookContainer()->register( 'RevisionDataUpdates', static function ( $title, $rendered, &$updates ) use ( $titles, &$suppress ) {
	if ( $suppress && $title->getPrefixedText() === $titles[1] ) {
		$updates = array_values( array_filter( $updates, static fn ( $u ) => !$u instanceof \MediaWiki\Deferred\LinksUpdate\LinksUpdate ) );
	}
} );
$flush();
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
checkRefresh( $p['state'] === 'report' && $p['next'] === 2 && $p['confirmedTotal'] === 1 &&
	$p['results'][0]['maintenanceStatus'] === 'requested-unconfirmed' &&
	$p['results'][0]['nativeLinkUpdateObserved'] === false, 'native acknowledgement without completion does not stop independent refresh' );
$previousReport = basename( $p['approvalUrl'] );
$previousText = $store->find( $previousReport, true )->uaior_text;
checkRefresh( $store->decide( $store->find( $previousReport ), 'stopped', 'Await delayed fixture update' ), 'pending report deferred by owner' );
$e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$suppress = false;
$flush(); sleep( 2 );
$native->api( [ 'action' => 'purge', 'pageids' => $items[1]->pageId, 'forcelinkupdate' => 1,
	'assert' => 'user', 'assertuser' => $ctx->getUser()->getName() ], true );
$flush();
$p = $e->invoke( 'order-resume', (object)[ 'orderId' => $id ] );
checkRefresh( $p['state'] === 'report' && $p['next'] === 2 && $p['results'][0]['status'] === 'observed-later' &&
	$store->find( $previousReport, true )->uaior_text === $previousText, 'deferred report rechecked without rewriting previous review' );
$flush();
$p0 = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 2 ] );
checkRefresh( $p0['processedInPackage'] === 0, 'report-only resumption cannot start another write' );
approveRefresh( $store, $p );
$e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$suppress = true;
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Legacy 0.6.1 halted order fixture' ] );
$id = $r['orderId'];
approveRefresh( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => [ $items[1], $items[2] ] ] );
approveRefresh( $store, $r );
$flush();
$p = $e->invoke( 'refresh-page-links', (object)[ 'orderId' => $id, 'expectedNext' => 0 ] );
checkRefresh( $p['state'] === 'ready' && $p['next'] === 1 && $p['results'][0]['status'] === 'unconfirmed', 'isolated pending result persisted before the next page' );
// Simulate an existing 0.6.1 halted row exactly as stored by the previous engine.
$legacy = $p['results'];
unset( $legacy[0]['continueAllowed'], $legacy[0]['refreshRequestedAt'] );
$db->newUpdateQueryBuilder()->update( 'uai_order' )->set( [
	'uaio_state' => 'halted', 'uaio_results' => json_encode( $legacy, JSON_THROW_ON_ERROR ),
] )->where( [ 'uaio_id' => $id ] )->caller( __METHOD__ )->execute();
$flush();
$suppress = false;
sleep( 2 );
// Model the later independent native update. This is a fixture action, not an engine replay.
$native->api( [ 'action' => 'purge', 'pageids' => $items[1]->pageId, 'forcelinkupdate' => 1,
	'assert' => 'user', 'assertuser' => $ctx->getUser()->getName() ], true );
$flush();
$p = $e->invoke( 'order-resume', (object)[ 'orderId' => $id ] );
checkRefresh( $p['state'] === 'approval' && $p['next'] === 1 &&
	$p['results'][0]['status'] === 'observed-later' &&
	$p['results'][0]['nativeLinkUpdateObserved'] === false &&
	$p['results'][0]['followUp']['originalRequestAttribution'] === 'unproven',
	'legacy halted order reconciled by later primary evidence; same checkpoint; fresh approval' );
$flush();
$p0 = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 1 ] );
checkRefresh( $p0['processedInPackage'] === 0, 'resumed order still requires approval' );
approveRefresh( $store, $p );
$flush();
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0 ] );
checkRefresh( $p['processedInPackage'] === 0 && $p['next'] === 1, 'old legacy index cannot replay' );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 1 ] );
checkRefresh( $p['state'] === 'report' && $p['confirmedTotal'] === 1 && $p['observedLaterTotal'] === 1 &&
	$p['exceptionTotal'] === 0 && $p['processedInPackage'] === 1, 'remaining page only; separate later evidence in report' );
$log = (new \AEWI\UserAI\OrderLogReader( $db ))->page( 0, 50, 'all' );
$entry = array_values( array_filter( $log['orders'], static fn ( $entry ) => $entry['engineOrderId'] === $id ) )[0];
checkRefresh( $entry['failures'] === [] && count( $entry['laterObservations'] ) === 1,
	'logbook separates later evidence from unresolved failures' );
echo "PASS all refresh fixture assertions\n";
