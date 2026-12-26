<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Permissions\Authority;
use MediaWiki\User\User;

/** Same participant projection and name visibility on every order page. */
final class OrderParticipants {
	public static function ids( ?object $order, object $review ): array {
		return [
			'requesterId' => (int)( $order->uaio_requester ?? $review->uaior_owner ),
			'assigneeId' => (int)( $order->uaio_assignee ?? $review->uaior_actor ),
			'executorId' => $order ? (int)$order->uaio_actor : null,
		];
	}

	public static function userLabel( Authority $authority, ?int $id ): string {
		if ( !$id ) { return '—'; }
		$user = User::newFromId( $id );
		if ( $user->isHidden() && !$authority->isAllowed( 'hideuser' ) ) { return '—'; }
		return $user->getName() ?: '#' . $id;
	}
}
