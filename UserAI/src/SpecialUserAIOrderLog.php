<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Html\Html;
use MediaWiki\Session\CookieSessionProvider;
use MediaWiki\SpecialPage\SpecialPage;

final class SpecialUserAIOrderLog extends SpecialPage {
	private const PAGE_SIZE = 25;

	public function __construct() {
		parent::__construct( 'UserAIOrderLog' );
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
		$owner = $this->getUser()->getId();
		$actor = $config->get( 'UserAIAssistants' )[$owner] ?? null;
		if ( !$config->get( 'UserAIEnabled' ) || !$config->get( 'UserAIRequireConnectionApproval' ) ||
			!is_int( $actor ) || ConnectionGate::owner( $config, $actor ) !== $owner ||
			$request->getHeader( 'Authorization' ) || $request->getHeader( ConnectionGate::HEADER ) ||
			!( $request->getSession()->getProvider() instanceof CookieSessionProvider ) ||
			!$this->getContext()->getAuthority()->isAllowed( 'read' )
		) {
			$out->addWikiMsg( 'userai-order-review-unavailable' );
			return;
		}

		$offset = min( PHP_INT_MAX - self::PAGE_SIZE, max( 0, $request->getInt( 'offset' ) ) );
		[ $orders, $more ] = ConnectionGate::reviews()->logPage( $owner, $actor, $offset, self::PAGE_SIZE );
		if ( !$orders ) {
			$out->addWikiMsg( 'userai-order-log-empty' );
		}
		foreach ( $orders as $task => $rows ) {
			$out->addHTML( Html::element( 'h2', [], $task ) );
			$list = '';
			foreach ( $rows as $row ) {
				$list .= Html::rawElement( 'li', [], $this->reviewLink( $row ) );
			}
			$out->addHTML( Html::rawElement( 'ul', [], $list ) );
		}
		$links = [];
		if ( $offset > 0 ) {
			$links[] = $this->pageLink( max( 0, $offset - self::PAGE_SIZE ), 'userai-order-log-newer' );
		}
		if ( $more ) {
			$links[] = $this->pageLink( $offset + self::PAGE_SIZE, 'userai-order-log-older' );
		}
		if ( $links ) {
			$out->addHTML( Html::rawElement( 'p', [], implode( ' · ', $links ) ) );
		}
	}

	private function reviewLink( object $row ): string {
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
		$link = Html::element( 'a', [ 'href' => $url ], $this->msg( 'userai-order-log-phase-' . $phase )->text() );
		$details = $this->msg( 'userai-order-log-status-' . $label )->text();
		if ( $status === 'stopped' && $decision === 'approved' ) {
			$details .= ' · ' . $this->msg( 'userai-order-log-status-revoked' )->text();
		}
		$time = $this->getLanguage()->userTimeAndDate(
			wfTimestamp( TS_MW, (int)( $row->uaior_decided ?? $row->uaior_created ) ), $this->getUser()
		);
		return $link . ' · ' . htmlspecialchars( $details . ' · ' . $time );
	}

	private function pageLink( int $offset, string $message ): string {
		$url = $this->getPageTitle()->getLocalURL( [ 'offset' => $offset ] );
		return Html::element( 'a', [ 'href' => $url ], $this->msg( $message )->text() );
	}
}
