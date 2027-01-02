<?php
/** Run only in a disposable MediaWiki 1.47 fixture, first with UAI_SLOT_PHASE=create,
 * then with UAI_SLOT_PHASE=read. The synthetic legacy role is not registered in read phase. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'fixture only' );
}
use AEWI\UserAI\NativeTools;
use MediaWiki\MediaWikiServices;
use MediaWiki\Context\RequestContext;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Title\Title;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\User\User;

$svc = MediaWikiServices::getInstance();
$ctx = new DerivativeContext( RequestContext::getMain() );
$admin = User::newFromName( 'Admin' );
$ctx->setUser( $admin );
$t = Title::newFromText( getenv( 'UAI_SLOT_TITLE' ) ?: 'UAI-Slot-068-test' );
$role = 'uai-retired-jsondata';
$phase = getenv( 'UAI_SLOT_PHASE' );
function slotCheck( bool $ok, string $msg ): void {
	if ( !$ok ) { throw new RuntimeException( $msg ); }
	echo "PASS $msg\n";
}
if ( $phase === 'create' ) {
	$svc->getSlotRoleRegistry()->defineRoleWithModel( $role, 'wikitext' );
	$page = $svc->getWikiPageFactory()->newFromTitle( $t );
	$up = $page->newPageUpdater( $admin );
	$up->setContent( 'main', ContentHandler::makeContent( 'First source', $t, 'wikitext' ) );
	$up->setContent( $role, ContentHandler::makeContent( '{"legacy":"test"}', $t, 'wikitext' ) );
	$r1 = $up->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable slot test' ), 0 );
	slotCheck( $r1 !== null, 'created multi-slot revision' );
	$up = $page->newPageUpdater( $admin );
	$up->setContent( 'main', ContentHandler::makeContent( 'Second source', $t, 'wikitext' ) );
	$r2 = $up->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable inherited slot test' ), 0 );
	slotCheck( $r2 !== null && $r2->getSlot( $role )->getOrigin() === $r1->getId(), 'secondary slot inherited' );
} elseif ( $phase === 'read' ) {
	$n = new NativeTools( $ctx );
	$rev = $svc->getRevisionLookup()->getRevisionByTitle( $t );
	$id = $rev->getId();
	slotCheck( !$svc->getSlotRoleRegistry()->isDefinedRole( $role ), 'legacy role intentionally unregistered' );
	$r = $n->invoke( 'get-revision', (object)[ 'revisionId' => $id ] );
	$x = $r->revisions[0]->slots;
	slotCheck( isset( $x->main->content ) && !isset( $x->{$role} ) && !isset( $x->main->contentStatus ), 'legacy response unchanged' );
	$r = $n->invoke( 'get-revision', (object)[ 'revisionId' => $id, 'includeSlots' => true ] );
	$x = $r->revisions[0]->slots;
	echo json_encode( $x, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n";
	slotCheck( $x->main->content === 'Second source' && $x->{$role}->content === '{"legacy":"test"}' &&
		$x->{$role}->registered === false && $x->{$role}->contentmodel === 'wikitext' &&
		$x->{$role}->size === 17 && $x->{$role}->originRevisionId === $rev->getParentId() &&
		$x->{$role}->contentStatus === 'ok', 'native all-slot read includes retired role, origin, model, size, source' );
	$r = $n->invoke( 'get-revision', (object)[ 'revisionId' => $id, 'includeSlots' => true, 'metadataOnly' => true ] );
	$x = $r->revisions[0]->slots;
	slotCheck( !isset( $x->main->content ) && !isset( $x->{$role}->content ) &&
		$x->{$role}->contentStatus === 'not-requested', 'metadata only omits all source' );
	$r = $n->invoke( 'get-revision', (object)[ 'revisionId' => $id, 'metadataOnly' => true ] );
	slotCheck( !isset( $r->revisions[0]->slots->main->content ), 'main metadata only' );
	try {
		$n->invoke( 'get-revision', (object)[ 'revisionId' => $id, 'includeSlots' => 'yes' ] );
		throw new LogicException( 'invalid schema accepted' );
	} catch ( InvalidArgumentException ) { echo "PASS invalid schema rejected\n"; }
	slotCheck( $svc->getRevisionLookup()->getRevisionByTitle( $t )->getId() === $id, 'revision not changed by inspection' );
} elseif ( $phase === 'hide' ) {
	// Test fixture only: simulate revision visibility after the role is retired.
	$rev = $svc->getRevisionLookup()->getRevisionByTitle( $t );
	$id = [ $rev->getId(), $rev->getParentId() ];
	$svc->getConnectionProvider()->getPrimaryDatabase()->newUpdateQueryBuilder()
		->update( 'revision' )->set( [ 'rev_deleted' => \MediaWiki\Revision\RevisionRecord::DELETED_TEXT ] )
		->where( [ 'rev_id' => $id ] )->caller( __METHOD__ )->execute();
	$svc->getConnectionProvider()->getPrimaryDatabase()->commit( __METHOD__ );
	echo "PASS fixture revision content hidden\n";
} elseif ( $phase === 'read-hidden' ) {
	$ctx->setUser( User::newFromId( 0 ) );
	$n = new NativeTools( $ctx );
	$rev = $svc->getRevisionLookup()->getRevisionByTitle( $t );
	foreach ( [ $rev->getId(), $rev->getParentId() ] as $id ) {
		$r = $n->invoke( 'get-revision', (object)[ 'revisionId' => $id, 'includeSlots' => true ] );
		foreach ( $r->revisions[0]->slots as $slot ) {
			slotCheck( !isset( $slot->content ) && !isset( $slot->originRevisionId ) &&
				$slot->contentStatus === 'hidden', 'hidden revision source and origin not disclosed' );
		}
	}
} elseif ( $phase === 'large' ) {
	$svc->getSlotRoleRegistry()->defineRoleWithModel( $role, 'wikitext' );
	$up = $svc->getWikiPageFactory()->newFromTitle( $t )->newPageUpdater( $admin );
	$up->setContent( 'main', ContentHandler::makeContent( str_repeat( 'x ', 250001 ), $t, 'wikitext' ) );
	$up->setContent( $role, ContentHandler::makeContent( '{"legacy":"test"}', $t, 'wikitext' ) );
	$rev = $up->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable size limit test' ), 0 );
	$n = new NativeTools( $ctx );
	$r = $n->invoke( 'get-revision', (object)[ 'revisionId' => $rev->getId(), 'includeSlots' => true ] );
	$x = $r->revisions[0]->slots;
	slotCheck( $x->main->contentStatus === 'too-large' && !isset( $x->main->content ) &&
		$x->{$role}->content === '{"legacy":"test"}', 'large main slot does not hide smaller extra slot' );
} else {
	throw new RuntimeException( 'Specify UAI_SLOT_PHASE' );
}
