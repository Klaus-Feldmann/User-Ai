<?php
// Run only on a disposable, isolated MediaWiki database. Auth is injected
// for lifecycle tests; the production connection gate is not bypassed.
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable test fixture only' );
}
use AEWI\UserAI\OrderEngine;
use AEWI\UserAI\OrderReviewStore;
use AEWI\UserAI\NativeTools;
use AEWI\UserAI\OrderLogReader;
use MediaWiki\MediaWikiServices;
$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
$ctx = new \MediaWiki\Context\DerivativeContext( \MediaWiki\Context\RequestContext::getMain() );
$ctx->setUser( \MediaWiki\User\User::newFromName( 'Admin' ) );
$actor = random_int( 100000, 900000 );
$owner = $actor + 1;
$store = new OrderReviewStore( $db );
function feedbackCheck( $ok, $label ) {
	if ( !$ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function feedbackEngine( $actor, $owner, $ctx, $db, $store ) {
	$rc = new ReflectionClass( OrderEngine::class );
	$e = $rc->newInstanceWithoutConstructor();
	foreach ( [
		'ctx' => $ctx, 'db' => $db, 'actor' => $actor, 'owner' => $owner, 'reviews' => $store,
		'connection' => (object)[ 'uaic_id' => str_repeat( 'a', 32 ) ], 'native' => new NativeTools( $ctx ),
	] as $name => $value ) { $rc->getProperty( $name )->setValue( $e, $value ); }
	return $e;
}
$e = feedbackEngine( $actor, $owner, $ctx, $db, $store );
$note = 'Bitte nur eindeutige Treffer – äöü.';
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Original' ] );
$id = $r['orderId']; $first = basename( $r['approvalUrl'] );
feedbackCheck( $store->decide( $store->find( $first ), 'approved', $note ), 'approve with note' );
$e = feedbackEngine( $actor, $owner, $ctx, $db, $store );
$r = $e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
feedbackCheck( $r['state'] === 'research' && $r['draft'] === 'Original' &&
	$r['review']['decision'] === 'approved' && $r['review']['feedback'] === $note, 'binding note persisted across engine instances' );
feedbackCheck( $r['canRevise'], 'optional revision available for ambiguous approved note' );
feedbackCheck( $e->invoke( 'order-run', (object)[ 'orderId' => $id ] )['state'] === 'research', 'draft approval alone cannot write' );
$e->invoke( 'order-checkpoint', (object)[ 'orderId' => $id, 'data' => (object)[ 'offset' => 12 ] ] );
$r = $e->invoke( 'order-revise', (object)[ 'orderId' => $id, 'draft' => 'Revised' ] );
feedbackCheck( $r['orderId'] === $id && $r['state'] === 'draft' && $r['planned'] === 0 &&
	$r['draft'] === 'Revised' && basename( $r['approvalUrl'] ) !== $first, 'same ID, new review' );
feedbackCheck( $store->find( $first, true )->uaior_feedback === $note &&
	$store->find( $first, true )->uaior_status === 'closed', 'old note retained and approval revoked' );
feedbackCheck( (array)$e->invoke( 'order-checkpoint', (object)[ 'orderId' => $id ] )['data'] === [], 'checkpoint reset for revised draft' );
feedbackCheck( $e->invoke( 'order-run', (object)[ 'orderId' => $id ] )['state'] === 'draft', 'fresh approval required' );
$store->decide( $store->find( basename( $r['approvalUrl'] ) ), 'approved', '' );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => [
	(object)[ 'action' => 'create', 'title' => 'UAI-FeedbackFixture-' . $actor, 'source' => 'Test', 'summary' => 'test' ],
] ] );
$fields = basename( $r['approvalUrl'] );
$store->decide( $store->find( $fields ), 'approved', 'Different source' );
$r = $e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
feedbackCheck( $r['state'] === 'stopped' && $r['review']['feedback'] === 'Different source' && $r['canRevise'], 'concrete plan with note is NOT approved' );
feedbackCheck( $e->invoke( 'order-run', (object)[ 'orderId' => $id ] )['next'] === 0, 'feedback-stopped plan cannot write' );
$r = $e->invoke( 'order-revise', (object)[ 'orderId' => $id, 'draft' => 'Revised plan' ] );
feedbackCheck( $r['orderId'] === $id && $r['planned'] === 0 && $r['state'] === 'draft', 'old plan discarded' );
$last = basename( $r['approvalUrl'] );
$store->decide( $store->find( $last ), 'stopped', 'Old alpha.4-compatible note' );
$r = $e->invoke( 'order-status', (object)[ 'orderId' => $id ] );
feedbackCheck( $r['canRevise'] && $r['review']['decision'] === 'changes', 'historical feedback-stopped draft recoverable' );
$other = $e->invoke( 'order-create', (object)[ 'draft' => 'Other active order' ] );
feedbackCheck( $e->invoke( 'order-revise', (object)[ 'orderId' => $id, 'draft' => 'Blocked' ] )['revised'] === false, 'cannot reopen while another order active' );
$e->invoke( 'order-stop', (object)[ 'orderId' => $other['orderId'] ] );
feedbackCheck( $e->invoke( 'order-revise', (object)[ 'orderId' => $other['orderId'], 'draft' => 'Blocked' ] )['revised'] === false, 'plain stop not permission to reopen' );
$r = $e->invoke( 'order-revise', (object)[ 'orderId' => $id, 'draft' => 'Recovered' ] );
feedbackCheck( $r['state'] === 'draft' && $r['orderId'] === $id, 'legacy stopped order recovered with fresh approval' );
$otherEngine = feedbackEngine( $actor, $owner + 10, $ctx, $db, $store );
feedbackCheck( $otherEngine->invoke( 'order-status', (object)[ 'orderId' => $id ] )['state'] === 'draft', 'central editor can read order' );
$log = (new OrderLogReader( $db ))->page( 0, 10, 'current' );
$entry = array_values( array_filter( $log['orders'], fn ($o) => $o['engineOrderId'] === $id ) )[0];
feedbackCheck( count( $entry['reviews'] ) === 5 && $entry['state'] === 'draft', 'single logbook entry with all five reviews' );
$e->invoke( 'order-stop', (object)[ 'orderId' => $id ] );
