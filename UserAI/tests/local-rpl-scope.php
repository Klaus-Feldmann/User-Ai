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
$owner = \MediaWiki\User\User::newFromName( 'Admin' )->getId();
$actual = \MediaWiki\User\User::newFromName( 'RPLRegression' . random_int( 100000, 999999 ) );
$actual->addToDatabase();
$ctx->setUser( $actual );
$services->getUserGroupManager()->addUserToGroup( $actual, 'sysop' );
$services->getUserGroupManager()->addUserToGroup( $ctx->getUser(), 'uai-editor' );
$ctx->setRequest( new \MediaWiki\Request\DerivativeRequest( $ctx->getRequest(), [], true ) );
$native = new NativeTools( $ctx );
$actor = $actual->getId();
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
$prefix = 'UAI-RPL-' . $actor;
$root = 'Category:' . $prefix;
$edit( $root, 'Fixture category' );
$edit( $prefix . '-a', '[[' . $root . ']]' );
$edit( $prefix . '-b', '[[' . $root . ']]' );
$t = Title::newFromText( $root );
$s = RefreshPageLinks::pageState( $t );
$plan = static fn ( $limit, $partial ) => \AEWI\RefreshPageLinks\BatchPlan::buildForMaintenance(
    $ctx->getAuthority(), $t, $s['pageId'], $s['revisionId'], 'category', $limit, $partial )->getValue();
$a = $plan( 2, false );
checkRefresh( !$a['complete'] && $a['limitExceeded'] && $a['pages'] === [], 'overflow requests decision without selecting writes' );
$a = $plan( 2, true );
checkRefresh( !$a['complete'] && count( $a['pages'] ) === 2 && !in_array( $s['pageId'], array_column( $a['pages'], 'pageid' ) ), 'explicit partial selection excludes root' );
$a = $plan( 3, false );
checkRefresh( $a['complete'] && count( $a['pages'] ) === 3 && $a['pages'][2]['pageid'] === $s['pageId'], 'exact limit accepted, root last' );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'RPL category scope fixture' ] );
$id = $r['orderId'];
approveRefresh( $store, $r );
$p = $e->invoke( 'order-submit-rpl', (object)[ 'orderId' => $id, 'title' => $root, 'scope' => 'category' ] );
checkRefresh( $p['planned'] === 3 && $p['state'] === 'approval' && $p['orderKind'] === 'maintenance', 'one scope creates immutable maintenance plan' );
approveRefresh( $store, $p );
$flush();
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
checkRefresh( $p['confirmedTotal'] === 3 && $p['results'][2]['title'] === $root && $p['results'][0]['rplStatus'] === 'confirmed', 'actual RPL API invoked, root last and all confirmed' );
foreach ( $a['pages'] as $entry ) {
    checkRefresh( RefreshPageLinks::pageState( Title::newFromText( $entry['title'] ) )['revisionId'] === $entry['revid'], 'no revision change: ' . $entry['title'] );
}
approveRefresh( $store, $p );
$e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'RPL root guard fixture' ] );
$id = $r['orderId'];
approveRefresh( $store, $r );
$p = $e->invoke( 'order-submit-rpl', (object)[ 'orderId' => $id, 'title' => $root, 'scope' => 'category' ] );
approveRefresh( $store, $p );
$edit( $prefix . '-a', 'Changed revision [[' . $root . ']]' );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
checkRefresh( $p['results'][0]['status'] === 'skipped' && $p['results'][2]['status'] === 'skipped' && $p['confirmedTotal'] === 1, 'root skipped after related revision conflict' );
approveRefresh( $store, $p );
$e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
$limits = new \ReflectionMethod( OrderEngine::class, 'plan' );
try { $limits->invoke( $e, array_fill( 0, 501, [ 'action' => 'create' ] ) ); $rejected = false; }
catch ( InvalidArgumentException $x ) { $rejected = str_contains( $x->getMessage(), '500' ); }
checkRefresh( $rejected, '501 content operations denied' );
checkRefresh( \AEWI\UserAI\OrderLimits::maximum( [ ['action' => 'refresh-page-links'] ] ) === 5000, 'maintenance maximum 5000' );
$project = \AEWI\UserAI\OrderLimits::project( ['planned' => 5000, 'results' => array_fill( 0, 5000, ['status' => 'confirmed'] )], 4900 );
checkRefresh( count( $project['results'] ) === 100 && $project['confirmedTotal'] === 5000 && $project['nextResultOffset'] === null, 'large results paginate without loss of totals' );
$catalog = json_decode( \AEWI\UserAI\ToolCatalog::read( false ) );
$tool = current( array_filter( $catalog->tools, static fn ( $t ) => $t->name === 'order-submit-rpl' ) );
checkRefresh( $tool !== false, 'RPL tool visible in live tool catalog' );
NativeTools::validate( $tool->inputSchema, (object)[ 'orderId' => $id, 'title' => $root, 'scope' => 'category', 'allowPartial' => true ] );
checkRefresh( true, 'partial confirmation argument accepted by tool schema' );
$sample = array_fill( 0, 5000, ['action' => 'refresh-page-links', 'title' => str_repeat( 'x', 255 ),
    'summary' => 'RPL (category): partial selection; root excluded', 'pageId' => 999999, 'baseRevisionId' => 999999,
    'provider' => 'rpl', 'rplRoot' => false] );
$serialized = \AEWI\UserAI\OrderLimits::report( $sample );
checkRefresh( strlen( $serialized ) < 4 * 1024 * 1024 && json_decode( $serialized, true ) === $sample, '5000 long-title plan fits maintenance byte bound, lossless' );
echo "ALL UAI RPL SCOPE TESTS PASS\n";
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Bounded RPL test' ] );
$id = $r['orderId'];
approveRefresh( $store, $r );
$p = $e->invoke( 'order-submit-rpl', (object)[ 'orderId' => $id, 'title' => $root, 'scope' => 'category', 'selectionLimit' => 2 ] );
checkRefresh( $p['state'] === 'research' && $p['planned'] === 0 && $p['partialSelectionAvailable'] && $p['selectionLimit'] === 2, 'custom scope limit returns decision without plan' );
$p = $e->invoke( 'order-submit-rpl', (object)[ 'orderId' => $id, 'title' => $root, 'scope' => 'category', 'selectionLimit' => 2, 'allowPartial' => true ] );
checkRefresh( $p['state'] === 'approval' && $p['planned'] === 2 && !$p['rplScopeComplete'], 'approved partial scope has exact custom bound without root' );
$p = $e->invoke( 'order-close', (object)[ 'orderId' => $id ] );
checkRefresh( !$p['closed'] && $p['state'] === 'approval', 'active order cannot be ended without stopping first' );
$p = $e->invoke( 'order-stop', (object)[ 'orderId' => $id ] );
checkRefresh( $p['state'] === 'stopped', 'stop remains reversible' );
$p = $e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
checkRefresh( $p['canClose'] && $p['canResume'], 'stopped order offers both choices' );
$logReader = new \AEWI\UserAI\OrderLogReader( $db );
$stoppedEntry = current( array_filter( $logReader->page( 0, 50, 'all' )['orders'],
    static fn ( $r ) => $r['engineOrderId'] === $id ) );
checkRefresh( $stoppedEntry && $stoppedEntry['canResume'] && $stoppedEntry['canClose'], 'logbook enables both choices' );
$logPage = $services->getSpecialPageFactory()->getPage( 'UserAIOrderLog' );
$logPage->setContext( $ctx );
$render = new \ReflectionMethod( $logPage, 'showOrderState' );
$ctx->getOutput()->clearHTML();
$render->invoke( $logPage, $stoppedEntry, true, 0, 'current' );
$html = $ctx->getOutput()->getHTML();
checkRefresh( str_contains( $html, 'name="closeOrder"' ) && str_contains( $html, 'name="resumeOrder"' ) &&
    str_contains( $html, 'method="post"' ), 'stopped logbook renders both POST buttons' );
$ctx->getOutput()->clearHTML();
$render->invoke( $logPage, $stoppedEntry, false, 0, 'current' );
checkRefresh( !str_contains( $ctx->getOutput()->getHTML(), 'name="closeOrder"' ), 'no close button without management access' );
$before = (new \AEWI\UserAI\OrderControl( $db ))->globalRow( $id );
$p = $e->invoke( 'order-close', (object)[ 'orderId' => $id ] );
checkRefresh( $p['closed'] && $p['state'] === 'closed' && !$p['canResume'] && !$p['canClose'], 'permanent end does not confirm report and prevents resumption' );
$after = (new \AEWI\UserAI\OrderControl( $db ))->globalRow( $id );
checkRefresh( $after->uaio_plan === $before->uaio_plan && $after->uaio_results === $before->uaio_results && $after->uaio_review === $before->uaio_review, 'plan results and review identity retained' );
$p = $e->invoke( 'order-resume', (object)[ 'orderId' => $id ] );
checkRefresh( !$p['resumed'] && $p['state'] === 'closed', 'ended order cannot resume' );
$e->invoke( 'order-close', (object)[ 'orderId' => $id ] );
$events = \AEWI\UserAI\OrderEvents::list( $db, $after->uaio_task );
checkRefresh( count( array_filter( $events, static fn ( $r ) => $r['action'] === 'close' ) ) === 1, 'ending logged once and idempotent' );
$entries = (new \AEWI\UserAI\OrderLogReader( $db ))->page( 0, 50, 'all' )['orders'];
$entry = current( array_filter( $entries, static fn ( $r ) => $r['engineOrderId'] === $id ) );
checkRefresh( $entry && $entry['state'] === 'closed' && !$entry['canResume'] && !$entry['canClose'], 'logbook differentiates ended and confirmed' );
$ctx->getOutput()->clearHTML();
$render->invoke( $logPage, $entry, true, 0, 'current' );
checkRefresh( !str_contains( $ctx->getOutput()->getHTML(), 'name="closeOrder"' ) &&
    !str_contains( $ctx->getOutput()->getHTML(), 'name="resumeOrder"' ), 'ended logbook no longer shows stop or resume choice' );
foreach ( [ 'executing', 'stop-requested', 'halted', 'ready', 'closed' ] as $state ) {
    checkRefresh( !\AEWI\UserAI\OrderControl::canClose( (object)[ 'uaio_state' => $state ] ), 'close forbidden in state ' . $state );
}
echo "ALL UAI 0.6.4 TESTS PASS\n";
