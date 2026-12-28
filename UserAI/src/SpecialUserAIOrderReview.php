<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Session\CookieSessionProvider;
use MediaWiki\SpecialPage\UnlistedSpecialPage;

final class SpecialUserAIOrderReview extends UnlistedSpecialPage {
	public function __construct() {
		parent::__construct( 'UserAIOrderReview' );
	}

	public function getRestriction(): string {
		return 'userai-manage-orders';
	}

	public function execute( $subPage ): void {
		$this->setHeaders();
		$out = $this->getOutput();
		$out->setPageTitle( $this->msg( 'userai-order-review-title' )->text() );
		$out->disableClientCache();
		$out->setCdnMaxage( 0 );
		$out->setPreventClickjacking( true );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$this->requireLogin();

		$request = $this->getRequest();
		$config = $this->getConfig();
		$id = (string)$subPage;
		if ( !$config->get( 'UserAIEnabled' ) || !$config->get( 'UserAIRequireConnectionApproval' ) ||
			$request->getHeader( 'Authorization' ) ||
			$request->getHeader( ConnectionGate::HEADER ) ||
			!( $request->getSession()->getProvider() instanceof CookieSessionProvider ) ||
			!OrderAccess::allowed( $this->getAuthority() )
		) {
			$out->addWikiMsg( 'userai-order-review-unavailable' );
			return;
		}

		$store = ConnectionGate::reviews();
		$row = $store->find( $id, true );
		if ( !$row ) {
			$out->addWikiMsg( 'userai-order-review-unavailable' );
			return;
		}
		$control = new OrderControl( MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase() );
		$order = $control->rowForTask( $row->uaior_task );
		$items = json_decode( $row->uaior_text, true );
		if ( ( $order && !OrderAccess::readableOrder( $this->getAuthority(), $order ) ) ||
			( is_array( $items ) && !OrderAccess::readableItems( $this->getAuthority(), $items ) ) ) {
			$out->addWikiMsg( 'userai-order-review-unavailable' );
			return;
		}
		$out->addBacklinkSubtitle( self::getTitleFor( 'UserAIOrderLog' ) );
		$participants = OrderParticipants::ids( $order, $row );
		$out->addHTML( Html::element( 'p', [], $this->msg( 'userai-order-participants',
			OrderParticipants::userLabel( $this->getAuthority(), $participants['requesterId'] ),
			OrderParticipants::userLabel( $this->getAuthority(), $participants['assigneeId'] ),
			OrderParticipants::userLabel( $this->getAuthority(), $participants['executorId'] ) )->text() ) );
		if ( $row->uaior_status === 'pending' && $row->uaior_phase !== 'report' &&
			(int)( $row->uaior_expires ?? PHP_INT_MAX ) <= time()
		) {
			$this->showText( $row );
			$out->addWikiMsg( 'userai-order-log-status-expired' );
			return;
		}
		if ( $request->wasPosted() && $request->getVal( 'decision' ) === 'save-note' ) {
			if ( !$this->getUser()->matchEditToken( $request->getVal( 'token' ) ?? '', $id ) ) {
				$out->addWikiMsg( 'sessionfailure' );
				return;
			}
			if ( $row->uaior_phase !== 'report' || $row->uaior_status !== 'approved' ) {
				$out->addWikiMsg( 'userai-order-review-unavailable' );
				return;
			}
			$note = str_replace( [ "\r\n", "\r" ], "\n", $request->getText( 'report-note' ) );
			if ( strlen( $note ) <= 32768 && $store->saveReportNote( $id,
				$request->getVal( 'note-hash' ) ?? '', $note, $this->getUser()->getId() ) ) {
				$out->redirect( $this->getPageTitle( $id )->getLocalURL(), '303' );
				return;
			}
			$this->showText( $row );
			$out->addWikiMsg( strlen( $note ) > 32768 ? 'userai-report-note-length' : 'userai-report-note-conflict' );
			$this->showReportNote( $row, $note, $request->getVal( 'note-hash' ) ?? '' );
			return;
		}

		$canRevoke = $row->uaior_status === 'approved' && $row->uaior_phase !== 'report' && ( !$order || $order->uaio_review === $id );
		if ( ( $order && $order->uaio_review !== $id ) || ( $row->uaior_status !== 'pending' && !$canRevoke ) ) {
			if ( $row->uaior_phase === 'report' ) {
				$this->showText( $row );
				if ( $row->uaior_feedback !== '' ) {
					$out->addHTML( Html::element( 'p', [], $this->msg( 'userai-order-review-feedback-report' )->text() . ': ' . $row->uaior_feedback ) );
				}
				$out->addWikiMsg( $row->uaior_status === 'approved'
					? 'userai-order-report-confirmed'
					: 'userai-order-report-deferred' );
				if ( $row->uaior_status === 'approved' ) { $this->showReportNote( $row ); }
			} else {
				$this->showText( $row );
				if ( $row->uaior_feedback !== '' ) {
					$out->addHTML( Html::element( 'p', [], $row->uaior_feedback ) );
				}
				$out->addWikiMsg( 'userai-order-review-saved' );
			}
			return;
		}
		if ( $request->wasPosted() ) {
			if ( !$this->getUser()->matchEditToken( $request->getVal( 'token' ) ?? '', $id ) ) {
				$out->addWikiMsg( 'sessionfailure' );
				return;
			}
			$feedback = trim( $request->getText( 'feedback' ) );
			if ( strlen( $feedback ) > 4000 ) {
				$out->addWikiMsg( 'userai-order-review-feedback-length' );
				$this->showForm( $row, $feedback );
				return;
			}
			$decision = $request->getVal( 'decision' ) ?? '';
			$saved = $store->withOrderLock( function () use ( $store, $row, $id, $decision, $feedback, $canRevoke ) {
				$current = $store->find( $id, true );
				$control = new OrderControl( MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase() );
				$order = $control->rowForTask( $row->uaior_task );
				if ( $order && $order->uaio_review !== $id ) { return false; }
				if ( !$current || $current->uaior_status !== $row->uaior_status ) { return false; }
				$saved = $canRevoke ? $decision === 'stopped' && $store->stop( $current ) :
					$store->decide( $current, $decision, $feedback );
				if ( $saved ) {
					OrderEvents::record( MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase(),
						$row->uaior_task, $this->getUser()->getId(), $row->uaior_phase . ':' . ( $canRevoke ? 'revoked' : OrderReviewStore::decisionStatus( $row->uaior_phase, $decision, $feedback ) ) );
					if ( $order ) {
						if ( $canRevoke ) {
							$control->stop( (int)$row->uaior_owner, (int)$row->uaior_actor, (int)$order->uaio_id, $this->getUser()->getId() );
						} else {
							$control->syncLocked( $order );
						}
					}
				}
				return $saved;
			} );
			if ( !$saved ) {
				$current = $store->find( $id );
				$expected = OrderReviewStore::decisionStatus( $row->uaior_phase, $decision, $feedback );
				if ( !in_array( $decision, [ 'approved', 'stopped' ], true ) || !$current ||
					$current->uaior_status !== $expected || $current->uaior_feedback !== $feedback ) {
					$out->addWikiMsg( 'userai-order-review-unavailable' );
					return;
				}
			}
			$out->redirect( $this->getPageTitle( $id )->getLocalURL(), '303' );
			return;
		}
		$this->showForm( $row, '', $canRevoke );
	}

	private function showText( object $row ): void {
		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.userai.orderReview.styles' );
		$out->addHTML( Html::element( 'h2', [ 'id' => 'userai-review-heading' ], $row->uaior_task ) );
		if ( $row->uaior_phase === 'fields' ) {
			$out->addHTML( $this->modelSummary( $row->uaior_text ) );
		}
		$out->addHTML( Html::element( 'div', [
			'class' => 'userai-review-text' . ( $row->uaior_phase === 'report' ? ' userai-review-report' : '' ), 'tabindex' => '0', 'role' => 'region',
			'aria-labelledby' => 'userai-review-heading',
		], $row->uaior_text ) );
	}

	/** Summarize exactly the saved review plan, never the current content of a page.
	 * Earlier UAI versions stored free-form review text; do not infer models from that.
	 */
	private function modelSummary( string $source ): string {
		$plan = json_decode( $source );
		if ( !is_array( $plan ) || !$plan || count( $plan ) > ( ( $plan[0]->action ?? null ) === 'refresh-page-links' ? OrderLimits::MAINTENANCE : OrderLimits::CONTENT ) ) {
			return '';
		}
		if ( ( $plan[0]->action ?? null ) === 'refresh-page-links' ) {
			foreach ( $plan as $change ) {
				if ( !is_object( $change ) || ( $change->action ?? null ) !== 'refresh-page-links' ||
					!is_string( $change->title ?? null ) || !is_string( $change->summary ?? null ) ||
					!is_int( $change->pageId ?? null ) || $change->pageId < 1 ||
					!is_int( $change->baseRevisionId ?? null ) || $change->baseRevisionId < 1 ||
					property_exists( $change, 'source' ) || property_exists( $change, 'contentModel' ) ) { return ''; }
			}
			return Html::element( 'p', [ 'class' => 'userai-review-models' ],
				$this->msg( 'userai-order-review-maintenance', count( $plan ) )->text() .
				( ( $plan[0]->provider ?? null ) === 'rpl' && !( $plan[count( $plan ) - 1]->rplRoot ?? false )
					? ' ' . $this->msg( 'userai-order-review-rpl-partial' )->text() : '' ) );
		}
		$counts = [];
		foreach ( $plan as $change ) {
			if ( !is_object( $change ) || !in_array( $change->action ?? null, [ 'create', 'update' ], true ) ||
				!is_string( $change->title ?? null ) || !is_string( $change->source ?? null ) ||
				!is_string( $change->summary ?? null ) ||
				( $change->action === 'update' && ( !is_int( $change->baseRevisionId ?? null ) || $change->baseRevisionId < 1 ) ) ) {
				return '';
			}
			$model = $change->contentModel ?? 'wikitext';
			if ( !is_string( $model ) || $model === '' ) {
				return '';
			}
			$counts[$model] = ( $counts[$model] ?? 0 ) + 1;
		}
		$styles = [
			'wikitext' => [ 'Wikitext', 'neutral' ],
			'javascript' => [ 'JavaScript', 'code' ],
			'css' => [ 'CSS', 'style' ],
			'sanitized-css' => [ 'Sanitized CSS', 'style' ],
			'json' => [ 'JSON', 'data' ],
			'Scribunto' => [ 'Scribunto (Lua)', 'code' ],
			'SWSSchema' => [ 'SWSSchema', 'data' ],
		];
		// Fixed order; CSS classes come only from the fixed mapping, not review content.
		$models = [];
		foreach ( array_keys( $styles + $counts ) as $model ) {
			if ( !isset( $counts[$model] ) ) {
				continue;
			}
			[ $label, $style ] = $styles[$model] ?? [ (string)$model, 'code' ];
			$models[] = Html::element( 'span', [
				'class' => 'userai-review-model userai-review-model-' . $style,
			], $label . ' (' . $counts[$model] . ')' );
		}
		return Html::rawElement( 'p', [ 'class' => 'userai-review-models' ],
			Html::element( 'strong', [], $this->msg( 'userai-order-review-content-models' )->text() ) .
			' ' . implode( ' · ', $models ) );
	}

	private function showForm( object $row, string $feedback = '', bool $canRevoke = false ): void {
		$this->showText( $row );
		$out = $this->getOutput();
		if ( $canRevoke && $row->uaior_feedback !== '' ) {
			$out->addHTML( Html::element( 'p', [], $row->uaior_feedback ) );
		}
		$isReport = $row->uaior_phase === 'report';
		$fields = Html::hidden( 'token', $this->getUser()->getEditToken( $row->uaior_id ) );
		if ( !$canRevoke ) {
			$fields .= Html::element( 'label', [ 'for' => 'userai-review-feedback' ],
				$this->msg( $isReport ? 'userai-order-review-feedback-report' :
					( $row->uaior_phase === 'draft' ? 'userai-order-review-feedback-draft' : 'userai-order-review-feedback' ) )->text() );
			$fields .= Html::element( 'textarea', [
				'id' => 'userai-review-feedback', 'name' => 'feedback', 'rows' => 2, 'maxlength' => 1000,
			], $feedback );
		}
		$isPackage = $row->uaior_phase === 'fields';
		$stopLabel = $isReport ? 'later' : ( $isPackage && $canRevoke ? 'revoke-package' : 'stop' );
		$buttons = $this->button( 'stopped', $stopLabel );
		if ( !$canRevoke ) {
			$buttons .= $this->button( 'approved', $isReport ? 'confirm' : ( $isPackage ? 'approve-package' : 'approve' ) );
		}
		$fields .= Html::rawElement( 'div', [ 'class' => 'userai-review-actions' ], $buttons );
		$out->addHTML( Html::rawElement( 'form', [
			'class' => 'userai-review-form', 'method' => 'post',
			'action' => $this->getPageTitle( $row->uaior_id )->getLocalURL(),
		], $fields ) );
	}

	private function showReportNote( object $row, ?string $unsaved = null, ?string $expectedHash = null ): void {
		$note = (string)$row->uaior_note;
		$fields = Html::hidden( 'token', $this->getUser()->getEditToken( $row->uaior_id ) ) .
			Html::hidden( 'note-hash', $expectedHash ?? hash( 'sha256', $note ) ) .
			Html::element( 'label', [ 'for' => 'userai-report-note' ], $this->msg( 'userai-report-note-label' )->text() ) .
			Html::element( 'textarea', [ 'id' => 'userai-report-note', 'name' => 'report-note', 'rows' => 12,
				'maxlength' => 32768 ], $unsaved ?? $note ) .
			Html::rawElement( 'div', [ 'class' => 'userai-review-actions' ],
				$this->button( 'save-note', 'save-note' ) );
		$this->getOutput()->addHTML( Html::rawElement( 'form', [
			'class' => 'userai-review-form', 'method' => 'post',
			'action' => $this->getPageTitle( $row->uaior_id )->getLocalURL(),
		], $fields ) );
	}

	private function button( string $value, string $label ): string {
		return Html::element( 'button', [ 'type' => 'submit', 'name' => 'decision', 'value' => $value ],
			$this->msg( 'userai-order-review-' . $label )->text() );
	}
}
