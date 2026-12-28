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

// Archive and restore a confirmed engine order, including a change of executor.
$task = 'Auftrag ' . $id;
$lookup = static function ( $scope, $id ) use ( $db ) {
    return current( array_filter( (new OrderLogReader( $db ))->page( 0, 50, $scope )['orders'],
        static fn ( $r ) => $r['engineOrderId'] === $id ) );
};
$originalRow = $control->globalRow( $id );
$confirmed = $lookup( 'current', $id );
centralCheck( $confirmed && $confirmed['state'] === 'confirmed' && $confirmed['canArchive'], 'confirmed engine order can archive immediately' );
$stoppedId = $second['orderId'];
$stopped = $lookup( 'current', $stoppedId );
centralCheck( $stopped && $stopped['state'] === 'stopped' && !$stopped['canArchive'], 'resumable order cannot archive' );
centralCheck( !$control->archiveTask( 'Auftrag ' . $stoppedId, true, $b ), 'server rejects archive of stopped order' );
centralCheck( $control->archiveTask( $task, true, $b ), 'archive confirmed order after takeover' );
$archived = $lookup( 'archived', $id );
centralCheck( !$lookup( 'current', $id ) && $archived && !$archived['canArchive'] && $archived['canRestore'] && $archived['state'] === 'confirmed', 'archived order disappears only from current view' );
centralCheck( (array)$originalRow === (array)$control->globalRow( $id ), 'archive leaves engine row completely unchanged' );
$row = $db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order_archive' )->where( [ 'uaia_task' => $task ] )->caller( __FILE__ )->fetchRow();
centralCheck( (int)$row->uaia_owner === $a+1 && (int)$row->uaia_actor === $a, 'archive identity retains original requester and assignee' );
centralCheck( $control->archiveTask( $task, true, $b ), 'repeated archive idempotent' );
$logPage = $svc->getSpecialPageFactory()->getPage( 'UserAIOrderLog' );
$logPage->setContext( $ctx );
$renderer = new ReflectionMethod( $logPage, 'showOrderState' );
$ctx->getOutput()->clearHTML();
$renderer->invoke( $logPage, $archived, true, 0, 'archived' );
$html = $ctx->getOutput()->getHTML();
centralCheck( str_contains( $html, 'value="restore" name="archiveAction"' ), 'archived order renders restore form' );
centralCheck( $control->archiveTask( $task, false, $a ), 'restore confirmed order' );
$restored = $lookup( 'current', $id );
centralCheck( $restored && $restored['state'] === 'confirmed' && $restored['canArchive'] && !$lookup( 'archived', $id ), 'restored order retains confirmation' );
centralCheck( (array)$originalRow === (array)$control->globalRow( $id ), 'restore leaves engine row completely unchanged' );
$ctx->getOutput()->clearHTML();
$renderer->invoke( $logPage, $restored, true, 0, 'current' );
centralCheck( str_contains( $ctx->getOutput()->getHTML(), 'value="archive" name="archiveAction"' ), 'confirmed order renders archive form' );
$ctx->getOutput()->clearHTML();
$renderer->invoke( $logPage, $restored, false, 0, 'current' );
centralCheck( !str_contains( $ctx->getOutput()->getHTML(), 'name="archiveAction"' ), 'archive form requires management access' );
centralCheck( $control->archiveTask( $task, false, $a ), 'repeated restore idempotent' );
$events = OrderEvents::list( $db, $task );
foreach ( [ 'archive' => $b, 'restore' => $a ] as $action => $performer ) {
    $matches = array_values( array_filter( $events, static fn ( $r ) => $r['action'] === $action ) );
    centralCheck( count( $matches ) === 1 && $matches[0]['userId'] === $performer, "$action logged only once with performer" );
}

// Permanently ended orders can be filed, without fabricating a completion report.
$stoppedTask = 'Auftrag ' . $stoppedId;
centralCheck( $control->close( $stoppedId, $b ), 'end stopped order' );
$ended = $lookup( 'current', $stoppedId );
centralCheck( $ended && $ended['state'] === 'closed' && $ended['canArchive'], 'ended engine order can archive' );
centralCheck( $control->archiveTask( $stoppedTask, true, $b ), 'archive ended order' );
$archivedEnded = $lookup( 'archived', $stoppedId );
centralCheck( $archivedEnded && $archivedEnded['state'] === 'closed' && !$archivedEnded['canResume'], 'archived ended order is not marked confirmed' );
centralCheck( $control->archiveTask( $stoppedTask, false, $b ), 'restore ended order' );
centralCheck( $lookup( 'current', $stoppedId )['state'] === 'closed', 'restored ended order cannot be resumed' );
centralCheck( !$control->archiveTask( 'Nonexistent fixture ' . $a, true, $b ), 'unknown task cannot be archived' );
foreach ( [ 'draft', 'research', 'approval', 'ready', 'executing', 'stop-requested', 'halted', 'stopped', 'report' ] as $state ) {
    centralCheck( !OrderControl::canArchive( (object)[ 'uaio_state' => $state ], [], time(),
        (object)[ 'uaior_status' => 'pending', 'uaior_expires' => time()+1000 ] ), "cannot archive state $state" );
}
echo "ALL UAI ARCHIVE TESTS PASS\n";
