<?php
/** Disposable wiki only; central log and cross-account execution. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable fixture only' );
}
use AEWI\UserAI\{ConnectionStore,NativeTools,OrderEngine,OrderReviewStore,OrderControl,OrderLogReader,OrderEvents};
use MediaWiki\MediaWikiServices;
$svc = MediaWikiServices::getInstance();
$db = $svc->getConnectionProvider()->getPrimaryDatabase();
$ctx = new \MediaWiki\Context\DerivativeContext( \MediaWiki\Context\RequestContext::getMain() );
$user = \MediaWiki\User\User::newFromName( 'Admin' );
$svc->getUserGroupManager()->addUserToGroup( $user, 'uai-editor' );
$ctx->setUser( $user );
$ctx->setRequest( new \MediaWiki\Request\DerivativeRequest( $ctx->getRequest(), [], true ) );
$reviews = new OrderReviewStore( $db );
$control = new OrderControl( $db );
$connections = new ConnectionStore( $db );
function centralCheck( $ok, $msg ) {
	if ( !$ok ) { throw new RuntimeException( $msg ); }
	echo "PASS $msg\n";
}
function centralEngine( $actor, $owner, $ctx, $db, $reviews, $connections ) {
	$c = $connections->create( $owner, $actor, [ 'consumer' => str_repeat( 'a', 32 ),
		'bearer' => str_repeat( 'b', 64 ), 'name' => 'Disposable fixture' ] );
	$connections->change( $connections->get( $c['id'] ), ConnectionStore::ACTIVE, time() + 3600 );
	// Only the isolated fixture injects identities to test multiple account pairs.
	$r = new ReflectionClass( OrderEngine::class );
	$e = $r->newInstanceWithoutConstructor();
	foreach ( [ 'ctx' => $ctx, 'db' => $db, 'actor' => $actor, 'owner' => $owner, 'reviews' => $reviews,
		'connection' => $connections->get( $c['id'] ), 'native' => new NativeTools( $ctx ) ] as $key => $value ) {
		$r->getProperty( $key )->setValue( $e, $value );
	}
	return $e;
}
$a = random_int( 10000000, 20000000 );
$b = $a + 2;
$e1 = centralEngine( $a, $a+1, $ctx, $db, $reviews, $connections );
$e2 = centralEngine( $b, $b+1, $ctx, $db, $reviews, $connections );
$r = $e1->invoke( 'order-create', (object)[ 'draft' => 'Shared order' ] );
$id = $r['orderId'];
$second = $e2->invoke( 'order-create', (object)[ 'draft' => 'Second order' ] );
centralCheck( $second['orderId'] === $id+1, 'unique consecutive numbers across accounts' );
$e2->invoke( 'order-stop', (object)[ 'orderId' => $second['orderId'] ] );
centralCheck( $e2->invoke( 'order-status', (object)[ 'orderId' => $id ] )['draft'] === 'Shared order', 'second editor can see first order' );
$reviews->decide( $reviews->find( basename( $r['approvalUrl'] ) ), 'approved', '' );
$e1->invoke( 'order-checkpoint', (object)[ 'orderId' => $id, 'data' => (object)[ 'saved' => true ] ] );
$prefix = 'UAI-central-' . $a . '-';
$r = $e1->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => array_map(
	static fn ( $n ) => (object)[ 'action' => 'create', 'title' => $prefix.$n, 'summary' => 'Fixture', 'source' => 'Test ' . $n ], [ 1,2 ] ) ] );
$reviews->decide( $reviews->find( basename( $r['approvalUrl'] ) ), 'approved', '' );
$svc->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$r = $e1->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 1 ] );
centralCheck( $r['next'] === 1 && $r['state'] === 'ready', 'first edit confirmed' );
$oldRevision = $r['results'][0]['revisionId'];
$r = $e2->invoke( 'order-stop', (object)[ 'orderId' => $id ] );
centralCheck( $r['state'] === 'stopped' && $r['next'] === 1, 'second editor stops first order' );
$r = $e2->invoke( 'order-resume', (object)[ 'orderId' => $id ] );
centralCheck( $r['state'] === 'approval' && $r['next'] === 1 && $r['assigneeId'] === $a && $r['requesterId'] === $a+1 && $r['executorId'] === $b, 'takeover retains original identities and next index; new approval' );
centralCheck( $e2->invoke( 'order-checkpoint', (object)[ 'orderId' => $id ] )['data']->saved, 'checkpoint retained' );
try { $e1->invoke( 'order-run', (object)[ 'orderId' => $id ] ); $denied = false; } catch ( RuntimeException ) { $denied = true; }
centralCheck( $denied, 'former executor cannot continue' );
$svc->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
centralCheck( $e2->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 1 ] )['processedInPackage'] === 0, 'resumed order needs fresh approval' );
$reviews->decide( $reviews->find( basename( $r['approvalUrl'] ) ), 'approved', '' );
$svc->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$r = $e2->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 1 ] );
centralCheck( $r['state'] === 'report' && $r['next'] === 2 && $r['processedInPackage'] === 1, 'resumed executor writes only remaining page' );
centralCheck( \MediaWiki\Title\Title::newFromText( $prefix.'1' )->getLatestRevID() === $oldRevision, 'confirmed edit not repeated' );
$events = OrderEvents::list( $db, 'Auftrag ' . $id );
$actors = array_column( $events, 'userId', 'action' );
centralCheck( $actors['create'] === $a && $actors['stop'] === $b && $actors['resume'] === $b && $actors['result:0'] === $a && $actors['result:1'] === $b, 'all actual action actors retained' );
$rows = ( new OrderLogReader( $db ) )->page( 0, 50, 'all' )['orders'];
$entry = array_values( array_filter( $rows, static fn ( $x ) => $x['engineOrderId'] === $id ) )[0];
centralCheck( $entry['assigneeId'] === $a && $entry['executorId'] === $b && count( $entry['reviews'] ) === 4, 'central log combines review history across accounts' );
$reviews->decide( $reviews->find( basename( $r['approvalUrl'] ) ), 'approved', '' );
