<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

use MediaWiki\Installer\DatabaseUpdater;

/** Offline update: retain all review UUIDs, results and archived records. */
final class OrderMigration {
	public static function migrate( DatabaseUpdater $updater ): void {
		$db = $updater->getDB();
		$db->doAtomicSection( __METHOD__, static function () use ( $db ): void {
			if ( $db->indexExists( 'uai_order', 'uaio_global_id', __METHOD__ ) ) {
				return;
			}
			if ( $db->newSelectQueryBuilder()->select( 'uaio_id' )->from( 'uai_order' )
				->where( [ 'uaio_state' => 'executing' ] )->caller( __METHOD__ )->fetchField() !== false ) {
				throw new \RuntimeException( 'UserAI: resolve executing orders before migration.' );
			}
			$tasks = [];
			$max = (int)$db->newSelectQueryBuilder()->select( 'MAX(uaioc_number)' )->from( 'uai_order_counter' )
				->caller( __METHOD__ )->fetchField();
			// Engine tasks take precedence over legacy records if their old numbers coincide.
			$tables = [ 'uai_order' => 'uaio', 'uai_order_review' => 'uaior',
				'uai_order_archive' => 'uaia', 'uai_progress' => 'uaip' ];
			foreach ( $tables as $table => $prefix ) {
				$fields = [ $prefix . '_owner', $prefix . '_actor', $prefix . '_task' ];
				$rows = $db->newSelectQueryBuilder()->select( $fields )->distinct()->from( $table )
					->orderBy( $fields )->caller( __METHOD__ )->fetchResultSet();
				foreach ( $rows as $row ) {
					$values = array_values( (array)$row );
					$key = json_encode( $values, JSON_THROW_ON_ERROR );
					$tasks[$key] = $values;
					if ( preg_match( '/(?:^| · )Auftrag ([1-9][0-9]*)$/D', $values[2], $m ) ) {
						$max = max( $max, (int)$m[1] );
					}
				}
			}
			$max = max( $max, (int)$db->newSelectQueryBuilder()->select( 'MAX(uaio_id)' )->from( 'uai_order' )
				->caller( __METHOD__ )->fetchField() );
			$used = [];
			foreach ( $tasks as [ $owner, $actor, $task ] ) {
				$old = preg_match( '/(?:^| · )Auftrag ([1-9][0-9]*)$/D', $task, $m ) ? (int)$m[1] : 0;
				$id = $old && !isset( $used[$old] ) ? $old : ++$max;
				$used[$id] = true;
				$new = 'Auftrag ' . $id;
				foreach ( $tables as $table => $prefix ) {
					$set = [ $prefix . '_task' => $new ];
					if ( $table === 'uai_order' ) { $set['uaio_id'] = $id; $set['uaio_requester'] = $owner; $set['uaio_assignee'] = $actor; }
					$db->newUpdateQueryBuilder()->update( $table )->set( $set )->where( [
						$prefix . '_owner' => $owner, $prefix . '_actor' => $actor, $prefix . '_task' => $task,
					] )->caller( __METHOD__ )->execute();
				}
				if ( $new !== $task ) { OrderEvents::record( $db, $new, null, 'migration: ' . $task ); }
			}
			$db->newDeleteQueryBuilder()->deleteFrom( 'uai_order_counter' )->where( '*' )->caller( __METHOD__ )->execute();
			$db->newInsertQueryBuilder()->insertInto( 'uai_order_counter' )->row( [
				'uaioc_actor' => 0, 'uaioc_number' => $max,
			] )->caller( __METHOD__ )->execute();
		} );
	}
}
