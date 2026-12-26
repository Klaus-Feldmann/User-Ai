<?php
/** Disposable MediaWiki fixture only. Tests all three real review views. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable fixture only' );
}
use AEWI\UserAI\ConnectionStore;
use AEWI\UserAI\OrderParticipants;
use MediaWiki\Config\{HashConfig,MultiConfig};
use MediaWiki\Context\{DerivativeContext,RequestContext};
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\User\User;

$svc = MediaWikiServices::getInstance();
$db = $svc->getConnectionProvider()->getPrimaryDatabase();
$factory = $svc->getSpecialPageFactory();
$admin = User::newFromName( 'Admin' );
$requester = User::newFromName( 'EtymologyAdmin' );
$prior = User::newFromId( 1 );
$svc->getUserGroupManager()->addUserToGroup( $admin, 'uai-editor' );
$admin = User::newFromId( $admin->getId() );
$ctx = new DerivativeContext( RequestContext::getMain() );
$ctx->setUser( $admin );
$ctx->setConfig( new MultiConfig( [ new HashConfig( [ 'UserAIRequireConnectionApproval' => true ] ), $ctx->getConfig() ] ) );
function reviewAssert( bool $ok, string $msg ): void {
	if ( !$ok ) { throw new RuntimeException( $msg ); }
	echo "PASS $msg\n";
}
function fixtureUuid(): string {
	$b = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 15 ) | 64 );
	$b[8] = chr( ( ord( $b[8] ) & 63 ) | 128 );
	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
}
$number = ( new ConnectionStore( $db ) )->nextOrderNumber();
$task = 'Auftrag ' . $number;
$ids = [];
foreach ( [ 'draft', 'fields', 'report' ] as $phase ) {
	$ids[$phase] = fixtureUuid();
	$db->newInsertQueryBuilder()->insertInto( 'uai_order_review' )->row( [
		'uaior_id' => $ids[$phase], 'uaior_owner' => $requester->getId(), 'uaior_actor' => $prior->getId(),
		'uaior_task' => $task, 'uaior_phase' => $phase, 'uaior_text' => 'Fixture text',
		'uaior_status' => $phase === 'report' ? 'approved' : 'closed',
		'uaior_feedback' => '', 'uaior_expires' => time()+3600, 'uaior_created' => time(),
		'uaior_decided' => time(), 'uaior_decision' => 'approved',
	] )->caller( __FILE__ )->execute();
}
$db->newInsertQueryBuilder()->insertInto( 'uai_order' )->row( [
	'uaio_id' => $number, 'uaio_actor' => $admin->getId(), 'uaio_owner' => $requester->getId(),
	'uaio_requester' => $requester->getId(), 'uaio_assignee' => $prior->getId(),
	'uaio_task' => $task, 'uaio_state' => 'closed', 'uaio_review' => $ids['report'],
	'uaio_draft' => 'Fixture text', 'uaio_plan' => '[]', 'uaio_checkpoint' => '{}',
	'uaio_results' => '[]', 'uaio_next' => 0, 'uaio_updated' => time(),
] )->caller( __FILE__ )->execute();
foreach ( $ids as $phase => $uuid ) {
	$page = $factory->getPage( 'UserAIOrderReview' );
	$ctx->setTitle( $page->getPageTitle( $uuid ) );
	$ctx->setOutput( new OutputPage( $ctx ) );
	$page->setContext( $ctx );
	$page->execute( $uuid );
	$html = $ctx->getOutput()->getHTML();
	$expected = $ctx->msg( 'userai-order-participants', $requester->getName(), $prior->getName(), $admin->getName() )->text();
	reviewAssert( str_contains( $html, htmlspecialchars( $expected, ENT_QUOTES ) ), "$phase shows original requester, assignee and current executor" );
	reviewAssert( str_contains( $ctx->getOutput()->getSubtitle(), 'UserAI-Auftragslogbuch' ) ||
		str_contains( $ctx->getOutput()->getSubtitle(), 'UserAIOrderLog' ), "$phase has native logbook subtitle backlink" );
}
$legacy = OrderParticipants::ids( null, (object)[ 'uaior_owner' => $requester->getId(), 'uaior_actor' => $prior->getId() ] );
reviewAssert( $legacy['executorId'] === null && $legacy['requesterId'] === $requester->getId(), 'legacy does not invent an executor' );
