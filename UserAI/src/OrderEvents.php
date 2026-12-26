<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

use Wikimedia\Rdbms\IDatabase;

final class OrderEvents {
	public static function record( IDatabase $db, string $task, ?int $user, string $action ): void {
		$db->newInsertQueryBuilder()->insertInto( 'uai_order_event' )->row( [
			'uaie_task' => $task, 'uaie_user' => $user, 'uaie_action' => $action, 'uaie_time' => time(),
		] )->caller( __METHOD__ )->execute();
	}
	public static function list( IDatabase $db, string $task ): array {
		$rows = $db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order_event' )
			->where( [ 'uaie_task' => $task ] )->orderBy( 'uaie_id' )->caller( __METHOD__ )->fetchResultSet();
		$result = [];
		foreach ( $rows as $r ) {
			$result[] = [ 'userId' => $r->uaie_user === null ? null : (int)$r->uaie_user,
				'action' => $r->uaie_action, 'time' => (int)$r->uaie_time ];
		}
		return $result;
	}
}
