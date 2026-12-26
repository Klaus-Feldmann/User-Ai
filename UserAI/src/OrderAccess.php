<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use Wikimedia\Rdbms\IDBAccessObject;

final class OrderAccess {
	public static function allowed( Authority $authority ): bool {
		return $authority->getUser()->isRegistered() && $authority->isAllowed( 'read' ) &&
			$authority->isAllowed( 'userai-manage-orders' ) &&
			in_array( 'uai-editor', MediaWikiServices::getInstance()->getUserGroupManager()
				->getUserGroups( $authority->getUser(), IDBAccessObject::READ_LATEST ), true );
	}

	/** Do not expose an approved plan or result for pages the requesting editor cannot read. */
	public static function readableItems( Authority $authority, array $items ): bool {
		foreach ( $items as $item ) {
			if ( !is_array( $item ) || !isset( $item['title'] ) ) { continue; }
			$title = \MediaWiki\Title\Title::newFromText( $item['title'] );
			if ( !$title || !$authority->authorizeRead( 'read', $title ) ) { return false; }
			foreach ( [ 'baseRevisionId', 'revisionId' ] as $key ) {
				if ( empty( $item[$key] ) ) { continue; }
				$rev = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( (int)$item[$key] );
				if ( !$rev || !$rev->userCan( \MediaWiki\Revision\RevisionRecord::DELETED_TEXT, $authority ) ) {
					return false;
				}
			}
		}
		return true;
	}
	public static function readableOrder( Authority $authority, object $row ): bool {
		return self::readableItems( $authority, json_decode( $row->uaio_plan, true, 512, JSON_THROW_ON_ERROR ) ) &&
			self::readableItems( $authority, json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR ) );
	}
}
