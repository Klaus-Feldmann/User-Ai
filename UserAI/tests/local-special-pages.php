<?php
/** Disposable MediaWiki 1.47 fixture only. */
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) {
	throw new RuntimeException( 'Disposable fixture only' );
}
use MediaWiki\MediaWikiServices;
use MediaWiki\Context\RequestContext;
use MediaWiki\User\User;
$services = MediaWikiServices::getInstance();
$factory = $services->getSpecialPageFactory();
$manager = $services->getUserGroupManager();
$context = RequestContext::getMain();
$admin = User::newFromName( 'Admin' );
function checkSpecial( bool $ok, string $message ): void {
	if ( !$ok ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}
foreach ( [ false, true ] as $member ) {
	if ( $member ) {
		$manager->addUserToGroup( $admin, 'uai-editor' );
	} else {
		$manager->removeUserFromGroup( $admin, 'uai-editor' );
	}
	$admin = User::newFromId( $admin->getId() );
	$context->setUser( $admin );
	$pages = $factory->getUsablePages( $admin, $context );
	checkSpecial( isset( $pages['UserAIOrderLog'] ) === $member, 'order log listed only for editor: ' . (int)$member );
	checkSpecial( !isset( $pages['UserAIOrderReview'] ), 'review stays unlisted' );
	checkSpecial( isset( $pages['UserAITools'] ), 'tools overview available' );
	foreach ( [ 'UserAIOrderLog', 'UserAIOrderReview' ] as $name ) {
		$page = $factory->getPage( $name );
		checkSpecial( $page->getRestriction() === 'userai-manage-orders', "$name declares native restriction" );
		checkSpecial( $page->userCanExecute( $admin ) === $member, "$name native restriction: " . (int)$member );
	}
	$index = $factory->getPage( 'Specialpages' );
	$index->setContext( $context );
	$context->getOutput()->clearHTML();
	$index->execute( null );
	checkSpecial( strlen( $context->getOutput()->getHTML() ) > 0, 'Special:SpecialPages renders: ' . (int)$member );
}
