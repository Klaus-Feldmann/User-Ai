<?php
/** Run ONLY in a disposable initialized UAI test wiki via maintenance/run.php eval. */
use AEWI\UserAI\OrderControl;
use AEWI\UserAI\OrderReviewStore;
use MediaWiki\MediaWikiServices;

$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
$owner = random_int( 10000000, 99999999 );
$actor = $owner + 100000000;
$task = 'Legacy fixture ' . bin2hex( random_bytes( 8 ) );
$reviews = new OrderReviewStore( $db );
$control = new OrderControl( $db );
function legacyCheck( $condition, $message ) {
	if ( !$condition ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}
function fixtureReview( $db, $owner, $actor, $task, $phase, $status, $decision = null, $created = true ) {
	$hex = bin2hex( random_bytes( 16 ) );
	$id = substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20);
	$db->newInsertQueryBuilder()->insertInto( 'uai_order_review' )->row( [
		'uaior_id' => $id, 'uaior_owner' => $owner, 'uaior_actor' => $actor, 'uaior_task' => $task,
		'uaior_phase' => $phase, 'uaior_status' => $status, 'uaior_text' => 'Fixture',
		'uaior_feedback' => '', 'uaior_expires' => time()+1800, 'uaior_created' => $created ? time()-60 : null,
		'uaior_decided' => $decision === null ? null : time()-30, 'uaior_decision' => $decision,
	] )->caller( __FUNCTION__ )->execute();
	return $id;
}
$draft = fixtureReview($db,$owner,$actor,$task,'draft','approved','approved');
$fields = fixtureReview($db,$owner,$actor,$task,'fields','approved','approved');
$pending = fixtureReview($db,$owner,$actor,$task,'report','pending');
$other = fixtureReview($db,$owner,$actor,$task.' other','draft','approved','approved');
$confirmedTask = $task.' confirmed';
$confirmedDraft = fixtureReview($db,$owner,$actor,$confirmedTask,'draft','approved','approved');
$confirmedReport = fixtureReview($db,$owner,$actor,$confirmedTask,'report','approved','approved');
legacyCheck(!$control->closeLegacy($owner+1,$actor,$task),'foreign owner rejected');
legacyCheck(!$control->closeLegacy($owner,$actor+1,$task),'foreign assistant rejected');
legacyCheck($reviews->find($draft,true)->uaior_status==='approved','rejected requests do not revoke approval');
$db->newInsertQueryBuilder()->insertInto('uai_progress')->ignore()->row([
	'uaip_owner'=>$owner,'uaip_actor'=>$actor,'uaip_task'=>$task,
	'uaip_status'=>'running','uaip_summary'=>'Fixture','uaip_updated'=>time(),
])->caller(__FILE__)->execute();
legacyCheck($control->closeLegacy($owner,$actor,$task),'owner closes legacy order');
$progress=$db->newSelectQueryBuilder()->select('uaip_task')->from('uai_progress')->where([
	'uaip_owner'=>$owner,'uaip_actor'=>$actor,'uaip_task'=>$task,
])->caller(__FILE__)->fetchField();
legacyCheck(!$progress,'matching stale progress removed');

foreach ([$draft,$fields] as $id) {
	$r=$reviews->find($id,true);
	legacyCheck($r->uaior_status==='closed' && $r->uaior_decision==='approved','approval history retained but invalidated');
}
legacyCheck($reviews->find($pending,true)->uaior_status==='stopped','pending report deferred not confirmed');
legacyCheck($reviews->find($other,true)->uaior_status==='approved','unrelated approval untouched');
legacyCheck($control->closeLegacy($owner,$actor,$task),'repeated closure idempotent');
legacyCheck($control->closeLegacy($owner,$actor,$confirmedTask),'confirmed legacy order remaining approval closed');
legacyCheck($reviews->find($confirmedReport,true)->uaior_status==='approved','confirmed report remains confirmed');
legacyCheck($reviews->find($confirmedDraft,true)->uaior_status==='closed','confirmed report stale approval invalidated');
[$orders] = $reviews->logPage(0,25);
legacyCheck(OrderControl::legacyState($orders[$task],time())==='legacy-ended','logbook indicates ended, no invented completion');
legacyCheck(!OrderControl::legacyHasOpenReviews($orders[$task]),'closed legacy has no remaining close control');
legacyCheck(OrderControl::legacyState($orders[$confirmedTask],time())==='confirmed','logbook confirms historical report');
$engineRow = $db->newSelectQueryBuilder()->select('*')->from('uai_order')->limit(1)->caller(__FILE__)->fetchRow();
if ($engineRow) {
	legacyCheck(!$control->closeLegacy((int)$engineRow->uaio_owner,(int)$engineRow->uaio_actor,$engineRow->uaio_task),'new engine order cannot be closed through legacy path');
}
legacyCheck($control->archiveTask($task,true,$owner),'legacy ended order can still archive');
[$archivedLegacy] = $reviews->logPage(0,50,'archived');
legacyCheck(isset($archivedLegacy[$task]),'legacy archive visible');
legacyCheck($control->archiveTask($task,false,$owner),'legacy restore works');
legacyCheck(!$control->archiveTask($task.' other',true,$owner),'open legacy order cannot archive');
legacyCheck($control->archiveTask($confirmedTask,true,$owner),'legacy confirmed order can archive');
legacyCheck($control->archiveTask($confirmedTask,false,$owner),'legacy confirmed restore works');
$oldTask = $task.' historical no date';
$oldDraft = fixtureReview($db,$owner,$actor,$oldTask,'draft','closed','approved',false);
$oldReport = fixtureReview($db,$owner,$actor,$oldTask,'report','approved','approved',false);
$oldOpen = $task.' historical open no date';
fixtureReview($db,$owner,$actor,$oldOpen,'draft','approved','approved',false);
$oldEnded = $task.' historical ended no date';
fixtureReview($db,$owner,$actor,$oldEnded,'draft','stopped',null,false);
$noDraft = $task.' historical no draft';
fixtureReview($db,$owner,$actor,$noDraft,'report','approved','approved',false);
legacyCheck($control->archiveTask($oldTask,true,$owner),'confirmed legacy missing date can archive');
legacyCheck($control->archiveTask($oldEnded,true,$owner),'ended legacy missing date can archive');
legacyCheck(!$control->archiveTask($oldOpen,true,$owner),'missing date does not bypass open approval guard');
legacyCheck(!$control->archiveTask($noDraft,true,$owner),'historical order still requires recorded draft');
legacyCheck($control->archiveTask($oldTask,false,$owner),'historical missing date can restore');
legacyCheck($reviews->find($oldDraft,true)->uaior_created===null && $reviews->find($oldReport,true)->uaior_created===null,'original missing dates preserved');
echo "ALL LEGACY ARCHIVE TESTS PASS\n";
