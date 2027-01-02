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
$ownerUser = $ctx->getUser();
$owner = $ownerUser->getId();
$actorUser = \MediaWiki\User\User::newFromName( 'RPLAssistant' . random_int( 100000, 999999 ) );
$actorUser->addToDatabase();
$services->getUserGroupManager()->addUserToGroup( $actorUser, 'uai-editor' );
$actor = $actorUser->getId();
$actorCtx = new \MediaWiki\Context\DerivativeContext( $ctx );
$actorCtx->setUser( $actorUser );
$actorCtx->setRequest( new \MediaWiki\Request\DerivativeRequest( $actorCtx->getRequest(), [], true ) );
$actorNative = new NativeTools( $actorCtx );
$store = new OrderReviewStore( $db );
$connectionStore = new ConnectionStore( $db );
$connection = $connectionStore->create( $owner, $actor, [
	'consumer' => str_repeat( 'a', 32 ), 'bearer' => str_repeat( 'b', 64 ), 'name' => 'Disposable fixture',
] );
$connectionStore->change( $connectionStore->get( $connection['id'] ), ConnectionStore::ACTIVE, time() + 3600 );
$rc = new ReflectionClass( OrderEngine::class );
$e = $rc->newInstanceWithoutConstructor();
foreach ( [
	'ctx' => $actorCtx, 'db' => $db, 'actor' => $actor, 'owner' => $owner, 'reviews' => $store,
	'connection' => $connectionStore->get( $connection['id'] ), 'native' => $actorNative,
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

use AEWI\RefreshPageLinks\Selection;
use AEWI\RefreshPageLinks\BatchStore;
use AEWI\RefreshPageLinks\BatchError;
$prefix = 'Overall-' . random_int( 100000, 999999 );
$root = 'Template:' . $prefix;
$edit( $root, 'Original source' );
$edit( 'Template:' . $prefix . '-B', '{{' . $prefix . '}}' );
for ( $i = 0; $i < 103; $i++ ) { $edit( "$prefix-$i", '{{' . $prefix . '-B}} {{' . $prefix . '}}' ); }
$t = Title::newFromText( $root );
$s = RefreshPageLinks::pageState( $t );
$selection = Selection::build( $ctx->getAuthority(), $t, $s['pageId'], $s['revisionId'], 'dependencies' );
checkRefresh( $selection->isOK(), 'native dependency discovery succeeds' );
$plan = $selection->getValue();
checkRefresh( count( $plan['pages'] ) === 105 && count( array_unique( array_column( $plan['pages'], 'pageid' ) ) ) === 105, 'deduplicated stored dependencies: 104 + root' );
checkRefresh( end( $plan['pages'] )['root'], 'root at end' );
$preview = $native->api( [ 'action' => 'refreshpagelinksplan', 'title' => $root, 'pageid' => $s['pageId'],
	'revid' => $s['revisionId'], 'scope' => 'dependencies', 'whole' => 1, 'limit' => 100 ], false )->refreshpagelinksplan;
checkRefresh( $preview->total === 105 && count( $preview->pages ) === 100 && count( $preview->roots ) === 1 &&
	$preview->roots[0]->pageid === $s['pageId'], 'actual read-only API supplies complete count and browser preview' );
$browser = new BatchStore( $ctx->getAuthority() );
$v = $browser->createOverall( $s['pageId'], $s['revisionId'], 'dependencies', BatchStore::hashOverallPreview( $plan, 100 ), 100 );
$batch = $v['id'];
while ( $v['state'] === 'ready' ) { $v = $browser->run( $s['pageId'], $batch, $v['next'] ); }
checkRefresh( $v['state'] === 'awaiting' && $v['next'] === 100 && $v['counts']['confirmed'] === 100, 'browser completed first 100 and kept five remaining' );

// UAI 0.6.9: same provider, only the authenticated connection owner may be read.
$beforeStatus = $browser->status( $s['pageId'] );
$own = $native->invoke( 'rpl-get-plan-status', (object)[ 'title' => $root ] );
checkRefresh( $own['state'] === 'awaiting' && $own['next'] === 100 && $own['remaining'] === 5 &&
	$own['counts']['confirmed'] === 100 && $own['storedResults'] === 100 &&
	$own['snapshotConsistent'] && !$own['canContinueViaUai'], 'actor may inspect own waiting plan without UAI approval, not reserve' );
$otherRead = $actorNative->invoke( 'rpl-get-plan-status', (object)[ 'title' => $root ] );
checkRefresh( $otherRead['state'] === 'none' && !isset( $otherRead['id'] ), 'unbound second account sees no foreign plan' );
$boundCtx = new \MediaWiki\Context\DerivativeContext( $actorCtx );
$boundCtx->setConfig( new \MediaWiki\Config\HashConfig( [
	'UserAIAssistants' => [ $owner => $actor ], 'UserAIRequireConnectionApproval' => true
] ) );
$method = new ReflectionMethod( \AEWI\UserAI\RplIntegration::class, 'readVerifiedPlanStatus' );
$verified = $connectionStore->get( $connection['id'] );
$readBound = static fn () => $method->invoke( null, $boundCtx, $t, $verified );
$boundStatus = $readBound();
checkRefresh( $boundStatus['planOwnerId'] === $owner && $boundStatus['id'] === $batch &&
	$boundStatus['remaining'] === 5 && $boundStatus['canContinueViaUai'], 'verified connection owner can inspect shared plan' );
foreach ( [ null, (object)array_replace( (array)$verified, [ 'uaic_owner' => $actor ] ),
	(object)array_replace( (array)$verified, [ 'uaic_state' => ConnectionStore::CLOSED ] ),
	(object)array_replace( (array)$verified, [ 'uaic_expires' => time() - 1 ] ) ] as $invalid ) {
	try { $method->invoke( null, $boundCtx, $t, $invalid ); $denied = false; }
	catch ( RuntimeException $statusError ) { $denied = true; }
	checkRefresh( $denied, 'unapproved, wrong-owner, closed or expired connection denied' );
}
try { $native->invoke( 'rpl-get-plan-status', (object)[ 'title' => $root, 'owner' => $actor ] ); $denied = false; }
catch ( InvalidArgumentException $statusError ) { $denied = true; }
checkRefresh( $denied, 'client cannot supply an owner override' );
// Simulate an authority narrowed by session permissions while retaining its UAI editor right.
$limited = new class( $actorUser ) extends \MediaWiki\Permissions\UltimateAuthority {
	public function isAllowed( string $permission, ?\MediaWiki\Permissions\PermissionStatus $status = null ): bool {
		return !in_array( $permission, [ 'refreshpagelinks', 'refreshpagelinks-batch' ], true ) &&
			parent::isAllowed( $permission, $status );
	}
};
$limitedCtx = new \MediaWiki\Context\DerivativeContext( $boundCtx );
$limitedCtx->setAuthority( $limited );
try { $method->invoke( null, $limitedCtx, $t, $verified ); $denied = false; }
catch ( \AEWI\UserAI\RplStatusFailure $statusError ) {
	$denied = $statusError->reason === 'rights-missing' &&
		str_contains( $statusError->getMessage(), 'refreshpagelinks, refreshpagelinks-batch' );
}
checkRefresh( $denied, 'restricted actor receives exact missing rights, not generic unavailable' );
$apiCtx = new \MediaWiki\Context\DerivativeContext( $actorCtx );
$apiCtx->setAuthority( $limited );
$apiCtx->setConfig( new \MediaWiki\Config\MultiConfig( [
	new \MediaWiki\Config\HashConfig( [ 'UserAIAssistants' => [ $owner => $actor ],
		'UserAIRequireConnectionApproval' => false ] ), $actorCtx->getConfig()
] ) );
try {
	( new NativeTools( $apiCtx ) )->api( [ 'action' => 'userai', 'operation' => 'native-tool',
		'toolname' => 'rpl-get-plan-status', 'toolargs' => json_encode( [ 'title' => $root ] ) ], false );
	$denied = false;
} catch ( \AEWI\UserAI\NativeApiFailure $statusError ) {
	$diagnostic = json_encode( $statusError->diagnostics );
	$denied = str_contains( $diagnostic, 'userai-rpl-status-error' ) &&
		str_contains( $diagnostic, 'rights-missing' ) && str_contains( $diagnostic, 'refreshpagelinks-batch' );
}
checkRefresh( $denied, 'MediaWiki API response preserves client-safe RPL error code and rights' );

$catalogEditor = json_decode( \AEWI\UserAI\ToolCatalog::read( false, true ), true );
$catalogReader = json_decode( \AEWI\UserAI\ToolCatalog::read( false, false ), true );
checkRefresh( in_array( 'rpl-get-plan-status', array_column( $catalogEditor['tools'], 'name' ), true ) &&
	!in_array( 'rpl-get-plan-status', array_column( $catalogReader['tools'], 'name' ), true ), 'catalog only advertises status to editors' );
checkRefresh( $browser->status( $s['pageId'] ) === $beforeStatus, 'all status checks leave the durable plan unchanged' );

$other = new BatchStore( $actorCtx->getAuthority() );
try { $other->requesterPlan( $s['pageId'] ); $bad = true; } catch ( BatchError $ex ) { $bad = false; }
checkRefresh( !$bad, 'different account cannot infer another plan as its own' );
try { $other->createOverall( $s['pageId'], $s['revisionId'], 'dependencies', BatchStore::hashOverallPreview( $plan, 100 ), 100 ); $conflict = false; }
catch ( BatchError $ex ) { $conflict = $ex->getMessage() === 'refreshpagelinks-other-plan-active'; }
checkRefresh( $conflict, 'second account cannot create an independent plan for the open root' );

$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Finish remaining RPL plan' ] );
$id = $r['orderId']; approveRefresh( $store, $r );
$p = $e->invoke( 'order-submit-rpl', (object)[ 'orderId' => $id, 'title' => $root ] );
checkRefresh( $p['planned'] === 5 && $p['state'] === 'approval', 'ordinary UAI order with title only reserves five remaining pages' );
checkRefresh( $browser->status( $s['pageId'] )['state'] === 'uai-reserved', 'browser cannot execute reserved section concurrently' );
checkRefresh( $readBound()['state'] === 'uai-reserved' && !$readBound()['canContinueViaUai'], 'status shows reservation without issuing a new one' );
$e->invoke( 'order-stop', (object)[ 'orderId' => $id ] );
$e->invoke( 'order-close', (object)[ 'orderId' => $id ] );
checkRefresh( $browser->status( $s['pageId'] )['state'] === 'awaiting' && $browser->status( $s['pageId'] )['next'] === 100, 'permanent stop before writes releases reservation, preserves browser results' );
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Finish remaining RPL plan again' ] );
$id = $r['orderId']; approveRefresh( $store, $r );
$p = $e->invoke( 'order-submit-rpl', (object)[ 'orderId' => $id, 'title' => $root ] );
checkRefresh( $p['planned'] === 5 && $p['state'] === 'approval', 'new ordinary order after cancellation reserves the same remainder' );
approveRefresh( $store, $p ); $flush();
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
echo json_encode( $p, JSON_UNESCAPED_UNICODE ) . "\n";
checkRefresh( $p['confirmedTotal'] === 5 && $p['results'][4]['title'] === $root, 'UAI executes remaining five including root last' );
$v = $browser->status( $s['pageId'] );
checkRefresh( $v['state'] === 'done' && $v['next'] === 105 && $v['counts']['confirmed'] === 105, 'shared original SQL plan complete, 105 confirmed, no duplicate' );
checkRefresh( $readBound()['state'] === 'done' && $readBound()['remaining'] === 0 && !$readBound()['canContinueViaUai'], 'status shows completed plan with no remainder' );
foreach ( $plan['pages'] as $entry ) { if ( RefreshPageLinks::pageState( Title::newFromText( $entry['title'] ) )['revisionId'] !== $entry['revid'] ) { throw new RuntimeException( 'Revision changed' ); } }
checkRefresh( true, 'all source revisions unchanged' );
