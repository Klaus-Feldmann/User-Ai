<?php
declare( strict_types = 1 );
require_once __DIR__ . '/../src/OrderControl.php';
use AEWI\UserAI\OrderControl;
function verify( bool $condition, string $label ): void {
	if ( !$condition ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function state( string $s, string $r, int $expires = 200 ): string {
	return OrderControl::effectiveState( (object)[ 'uaio_state' => $s ], (object)[
		'uaior_status' => $r, 'uaior_expires' => $expires,
	], 100 );
}
verify( state( 'draft', 'pending' ) === 'draft', 'pending draft' );
verify( state( 'draft', 'approved' ) === 'research', 'draft approval shown immediately' );
verify( state( 'approval', 'approved' ) === 'ready', 'writing approval shown immediately' );
verify( state( 'ready', 'stopped' ) === 'stopped', 'revoked approved plan cannot run' );
verify( state( 'research', 'stopped' ) === 'stopped', 'revoked research cannot continue' );
verify( state( 'draft', 'pending', 99 ) === 'stopped', 'expired approval cannot authorize' );
verify( state( 'report', 'approved' ) === 'closed', 'confirmed report has terminal state' );
verify( state( 'report', 'stopped' ) === 'stopped', 'deferred report not confirmed' );
verify( state( 'executing', 'stopped' ) === 'executing', 'uncertain execution never inferred finished' );
verify( state( 'stop-requested', 'stopped' ) === 'stop-requested', 'requested halt remains until result' );
verify( OrderControl::legacyState( [(object)['uaior_phase'=>'draft','uaior_status'=>'closed']], 100 ) === 'legacy-ended', 'old approved decision not current state' );
verify( OrderControl::legacyState( [(object)['uaior_phase'=>'fields','uaior_status'=>'approved']], 100 ) === 'legacy-open', 'old open approval distinct from engine' );
verify( OrderControl::legacyState( [(object)['uaior_phase'=>'report','uaior_status'=>'approved']], 100 ) === 'confirmed', 'old approved report preserved' );
verify( OrderControl::legacyHasOpenReviews( [(object)['uaior_phase'=>'draft','uaior_status'=>'approved']] ), 'legacy approval has close control' );
verify( OrderControl::legacyHasOpenReviews( [(object)['uaior_phase'=>'report','uaior_status'=>'pending']] ), 'legacy pending report has close control' );
verify( !OrderControl::legacyHasOpenReviews( [(object)['uaior_phase'=>'report','uaior_status'=>'approved']] ), 'confirmed report alone needs no close control' );
verify( !OrderControl::legacyHasOpenReviews( [(object)['uaior_phase'=>'draft','uaior_status'=>'closed']] ), 'closed legacy approvals have no close control' );
$feedback = (object)[ 'uaior_phase' => 'draft', 'uaior_status' => 'stopped',
	'uaior_decision' => 'changes', 'uaior_feedback' => 'Anmerkung' ];
$unwritten = (object)[ 'uaio_state' => 'stopped', 'uaio_next' => 0, 'uaio_results' => '[]' ];
verify( OrderControl::canRevise( $unwritten, $feedback ), 'stopped feedback draft can be revised' );
$unwritten->uaio_next = 1;
verify( !OrderControl::canRevise( $unwritten, $feedback ), 'attempted write prevents revision' );
$unwritten->uaio_next = 0;
$unwritten->uaio_state = 'stop-requested';
verify( !OrderControl::canRevise( $unwritten, $feedback ), 'uncertain write cannot be revised' );
$unwritten->uaio_state = 'stopped';
$feedback->uaior_decision = 'approved';
verify( !OrderControl::canRevise( $unwritten, $feedback ), 'revoked approved note cannot reopen' );
