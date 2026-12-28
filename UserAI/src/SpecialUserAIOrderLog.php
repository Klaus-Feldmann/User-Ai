<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Session\CookieSessionProvider;
use MediaWiki\SpecialPage\SpecialPage;

final class SpecialUserAIOrderLog extends SpecialPage {
	private const PAGE_SIZE = 25;

	public function __construct() {
		parent::__construct( 'UserAIOrderLog' );
	}

	public function getRestriction(): string {
		return 'userai-manage-orders';
	}

	public function execute( $subPage ): void {
		$this->setHeaders();
		$out = $this->getOutput();
		$out->disableClientCache();
		$out->setCdnMaxage( 0 );
		$out->setPreventClickjacking( true );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$this->requireLogin();

		$request = $this->getRequest();
		$config = $this->getConfig();
		$canManage = OrderAccess::allowed( $this->getAuthority() );
		if ( !$config->get( 'UserAIEnabled' ) || !$config->get( 'UserAIRequireConnectionApproval' ) || !$canManage ||
			$request->getHeader( 'Authorization' ) || $request->getHeader( ConnectionGate::HEADER ) ||
			!( $request->getSession()->getProvider() instanceof CookieSessionProvider ) ||
			!$this->getContext()->getAuthority()->isAllowed( 'read' )
		) {
			$out->addWikiMsg( 'userai-order-review-unavailable' );
			return;
		}

		$performer = $this->getUser()->getId();
		$scope = $request->getVal( 'scope' ) === 'archived' ? 'archived' : 'current';
		$offset = min( PHP_INT_MAX - self::PAGE_SIZE, max( 0, $request->getInt( 'offset' ) ) );
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$control = new OrderControl( $db );
		if ( $request->wasPosted() ) {
			$archiveTask = $request->getVal( 'archiveTask' );
			$archiveAction = $request->getVal( 'archiveAction' );

			$legacy = $request->getVal( 'closeLegacy' );
			if ( $archiveTask !== null ) {
				if ( $archiveTask === '' || strlen( $archiveTask ) > 120 ||
					!in_array( $archiveAction, [ 'archive', 'restore' ], true ) ||
					!$this->getUser()->matchEditToken( $request->getVal( 'token' ) ?? '',
						self::archiveTokenSalt( $archiveTask, $archiveAction ) ) ) {
					$out->addWikiMsg( 'sessionfailure' );
					return;
				}
				$ok = $control->archiveTask( $archiveTask, $archiveAction === 'archive', $performer );
				$offset = 0;
			} elseif ( $legacy !== null ) {
				if ( $legacy === '' || strlen( $legacy ) > 120 ||
					!$this->getUser()->matchEditToken( $request->getVal( 'token' ) ?? '', self::legacyTokenSalt( $legacy ) ) ) {
					$out->addWikiMsg( 'sessionfailure' );
					return;
				}
				$pair = $control->taskAccount( $legacy );
				$ok = $pair && $control->closeLegacy( (int)$pair->uaior_owner, (int)$pair->uaior_actor, $legacy, $performer );
			} else {
				$close = $request->getVal( 'closeOrder' ) !== null;
				$resume = $request->getVal( 'resumeOrder' ) !== null;
				$id = $request->getInt( $close ? 'closeOrder' : ( $resume ? 'resumeOrder' : 'stopOrder' ) );
				$salt = ( $close ? 'uai-close-' : ( $resume ? 'uai-resume-' : 'uai-stop-' ) ) . $id;
				if ( $id < 1 || !$this->getUser()->matchEditToken( $request->getVal( 'token' ) ?? '', $salt ) ) {
					$out->addWikiMsg( 'sessionfailure' );
					return;
				}
				$order = $control->globalRow( $id );
				if ( $close ) {
					$ok = $order && $control->close( $id, $performer );
				} elseif ( $resume && $order && OrderAccess::readableOrder( $this->getAuthority(), $order ) ) {
					try {
						$ok = (bool)$control->resume( $id, (int)$order->uaio_owner, (int)$order->uaio_actor, $performer, $this->getAuthority() );
					} catch ( \RuntimeException ) { $ok = false; }
				} elseif ( !$resume ) {
					$ok = $order && $control->stop( (int)$order->uaio_owner, (int)$order->uaio_actor, $id, $performer );
				} else { $ok = false; }
			}
			if ( !$ok ) {
				$out->addWikiMsg( 'userai-order-review-unavailable' );
				return;
			}
			$out->redirect( $this->getPageTitle()->getLocalURL( [ 'offset' => $offset, 'scope' => $scope ] ), '303' );
			return;
		}

		$nav = [];
		foreach ( [ 'current', 'archived' ] as $filter ) {
			$message = 'userai-order-log-scope-' . $filter;
			$nav[] = $filter === $scope ? Html::element( 'strong', [], $this->msg( $message )->text() ) :
				$this->pageLink( 0, $message, $filter );
		}
		$out->addHTML( Html::rawElement( 'p', [], implode( ' · ', $nav ) ) );
		$page = ( new OrderLogReader( $db ) )->page( $offset, self::PAGE_SIZE, $scope, $this->getAuthority() );
		if ( !$page['orders'] ) {
			$out->addWikiMsg( 'userai-order-log-empty-scope' );
		}
		foreach ( $page['orders'] as $entry ) {
			$out->addHTML( Html::element( 'h2', [], $entry['task'] ) );
			$this->showOrderState( $entry, $canManage, $offset, $scope );
			$out->addHTML( Html::element( 'p', [], $this->msg( 'userai-order-participants',
				OrderParticipants::userLabel( $this->getAuthority(), $entry['requesterId'] ), OrderParticipants::userLabel( $this->getAuthority(), $entry['assigneeId'] ),
				OrderParticipants::userLabel( $this->getAuthority(), $entry['executorId'] ) )->text() ) );
			$eventsHtml = '';
			foreach ( $entry['events'] as $event ) {
				$eventsHtml .= Html::element( 'div', [], $this->getLanguage()->userTimeAndDate(
					wfTimestamp( TS_MW, $event['time'] ), $this->getUser() ) . ' · ' .
					$event['action'] . ' · ' . OrderParticipants::userLabel( $this->getAuthority(), $event['userId'] ) );
			}
			if ( $eventsHtml !== '' ) {
				$out->addHTML( Html::rawElement( 'details', [], Html::element( 'summary', [], $this->msg( 'userai-order-actions', count( $entry['events'] ) )->text() ) . $eventsHtml ) );
			}
			$list = '';
			foreach ( $entry['reviews'] as $row ) {
				$list .= Html::rawElement( 'li', [], $this->reviewLink( $row, $canManage ) );
			}
			$out->addHTML( Html::rawElement( 'ul', [], $list ) );
			foreach ( $entry['failures'] as $failure ) {
				$out->addHTML( Html::element( 'pre', [], json_encode( $failure,
					JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) );
			}
			if ( $entry['laterObservations'] ) {
				$out->addHTML( Html::element( 'p', [], $this->msg( 'userai-order-log-later-observations' )->text() ) );
				foreach ( $entry['laterObservations'] as $observation ) {
					$out->addHTML( Html::element( 'pre', [], json_encode( $observation,
						JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) );
				}
			}
		}
		$links = [];
		if ( $offset > 0 ) {
			$links[] = $this->pageLink( max( 0, $offset - self::PAGE_SIZE ), 'userai-order-log-newer', $scope );
		}
		if ( $page['nextOffset'] !== null ) {
			$links[] = $this->pageLink( $page['nextOffset'], 'userai-order-log-older', $scope );
		}
		if ( $links ) {
			$out->addHTML( Html::rawElement( 'p', [], implode( ' · ', $links ) ) );
		}
	}

	private function showOrderState( array $entry, bool $canManage, int $offset, string $scope ): void {
		$out = $this->getOutput();
		$task = $entry['task'];
		$state = $entry['state'];
		$out->addHTML( Html::element( 'p', [], $this->msg( 'userai-order-log-overall',
			$this->msg( 'userai-order-log-state-' . $state )->text() )->text() ) );
		if ( $entry['archivedAt'] !== null ) {
			$date = $this->getLanguage()->userTimeAndDate( wfTimestamp( TS_MW, $entry['archivedAt'] ), $this->getUser() );
			$out->addHTML( Html::element( 'p', [], $this->msg( 'userai-order-log-archived-at', $date )->text() ) );
		}
		if ( !$canManage ) { return; }
		$fields = '';
		$message = '';
		if ( $entry['canRestore'] || $entry['canArchive'] ) {
			$action = $entry['archivedAt'] !== null ? 'restore' : 'archive';
			$fields = Html::hidden( 'archiveTask', $task ) . Html::hidden( 'archiveAction', $action ) .
				Html::hidden( 'token', $this->getUser()->getEditToken( self::archiveTokenSalt( $task, $action ) ) );
			$message = 'userai-order-log-' . $action;
		} elseif ( $entry['canStop'] ) {
			$id = $entry['engineOrderId'];
			$fields = Html::hidden( 'stopOrder', (string)$id ) .
				Html::hidden( 'token', $this->getUser()->getEditToken( 'uai-stop-' . $id ) );
			$message = 'userai-order-log-stop-order';
		} elseif ( $entry['canResume'] ) {
			$id = $entry['engineOrderId'];
			$fields = Html::hidden( 'resumeOrder', (string)$id ) .
				Html::hidden( 'token', $this->getUser()->getEditToken( 'uai-resume-' . $id ) );
			$message = 'userai-order-log-resume';
		} elseif ( $entry['canCloseLegacy'] ) {
			$fields = Html::hidden( 'closeLegacy', $task ) .
				Html::hidden( 'token', $this->getUser()->getEditToken( self::legacyTokenSalt( $task ) ) );
			$message = $state === 'confirmed' ? 'userai-order-log-close-legacy-permissions' : 'userai-order-log-close-legacy';
		}
		if ( $entry['canStop'] && $entry['canResume'] && $entry['archivedAt'] === null ) {
			$id = $entry['engineOrderId'];
			$resumeFields = Html::hidden( 'resumeOrder', (string)$id ) .
				Html::hidden( 'token', $this->getUser()->getEditToken( 'uai-resume-' . $id ) ) .
				Html::element( 'button', [ 'type' => 'submit', 'class' => 'cdx-button' ],
					$this->msg( 'userai-order-log-resume' )->text() );
			$out->addHTML( Html::rawElement( 'form', [
				'method' => 'post', 'action' => $this->getPageTitle()->getLocalURL( [ 'offset' => $offset, 'scope' => $scope ] ),
			], $resumeFields ) );
		}
		if ( $entry['canClose'] && $entry['archivedAt'] === null ) {
			$id = $entry['engineOrderId'];
			$closeFields = Html::hidden( 'closeOrder', (string)$id ) .
				Html::hidden( 'token', $this->getUser()->getEditToken( 'uai-close-' . $id ) ) .
				Html::element( 'button', [ 'type' => 'submit', 'class' => 'cdx-button cdx-button--action-destructive' ],
					$this->msg( 'userai-order-log-close-order' )->text() );
			$out->addHTML( Html::rawElement( 'form', [
				'method' => 'post', 'action' => $this->getPageTitle()->getLocalURL( [ 'offset' => $offset, 'scope' => $scope ] ),
			], $closeFields ) );
		}

		if ( $message !== '' ) {
			$class = 'cdx-button' . ( $entry['canStop'] || $entry['canCloseLegacy'] ? ' cdx-button--action-destructive' : '' );
			$fields .= Html::element( 'button', [ 'type' => 'submit', 'class' => $class ], $this->msg( $message )->text() );
			$out->addHTML( Html::rawElement( 'form', [
				'method' => 'post', 'action' => $this->getPageTitle()->getLocalURL( [ 'offset' => $offset, 'scope' => $scope ] ),
			], $fields ) );
		}
	}

	private static function archiveTokenSalt( string $task, string $action ): string {
		return 'uai-' . $action . '-' . hash( 'sha256', $task );
	}

	private static function legacyTokenSalt( string $task ): string {
		return 'uai-close-legacy-' . hash( 'sha256', $task );
	}

	private function reviewLink( object $row, bool $canManage ): string {
		$phase = $row->uaior_phase;
		$status = $row->uaior_status;
		if ( $status === 'pending' && $phase !== 'report' && (int)$row->uaior_expires <= time() ) {
			$status = 'expired';
		}
		$decision = $row->uaior_decision;
		$label = $decision ?? $status;
		if ( $phase === 'report' && $label === 'approved' ) {
			$label = 'confirmed';
		} elseif ( $phase === 'report' && $label === 'stopped' ) {
			$label = 'deferred';
		}
		$url = self::getTitleFor( 'UserAIOrderReview', $row->uaior_id )->getLocalURL();
		$phaseText = $this->msg( 'userai-order-log-phase-' . $phase )->text();
		$link = $canManage ? Html::element( 'a', [ 'href' => $url ], $phaseText ) : htmlspecialchars( $phaseText );
		$details = $this->msg( 'userai-order-log-status-' . $label )->text();
		if ( $status === 'closed' && $decision && $decision !== 'closed' ) {
			$details .= ' · ' . $this->msg( 'userai-order-log-status-closed' )->text();
		} elseif ( $status === 'stopped' && $decision === 'approved' ) {
			$details .= ' · ' . $this->msg( 'userai-order-log-status-revoked' )->text();
		}
		$timestamp = $row->uaior_decided ?? $row->uaior_created;
		$time = $timestamp ? $this->getLanguage()->userTimeAndDate( wfTimestamp( TS_MW, (int)$timestamp ), $this->getUser() ) : '—';
		$note = $phase === 'report' && $row->uaior_feedback !== ''
			? Html::element( 'p', [], $this->msg( 'userai-order-review-feedback-report' )->text() . ': ' . $row->uaior_feedback ) : '';
		return $link . ' · ' . htmlspecialchars( $details . ' · ' . $time ) . $note;
	}

	private function pageLink( int $offset, string $message, string $scope ): string {
		$url = $this->getPageTitle()->getLocalURL( [ 'offset' => $offset, 'scope' => $scope ] );
		return Html::element( 'a', [ 'href' => $url ], $this->msg( $message )->text() );
	}
}
