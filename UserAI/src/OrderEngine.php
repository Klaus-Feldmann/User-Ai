<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Context\IContextSource;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Parser\ParserOptions;
use Wikimedia\Timestamp\TimestampFormat as TS;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use AEWI\SWS\SWSExtension;
use AEWI\SWS\Domain\Identity\IdentityKind;
use AEWI\SWS\Persistence\MediaWiki\SchemaContentValidator;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use RuntimeException;
use InvalidArgumentException;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

/** Server-owned order and immutable approved plan. No client-side order files. */
final class OrderEngine {
	private IDatabase $db;
	private OrderReviewStore $reviews;
	private int $owner;
	private int $actor;
	private object $connection;
	private NativeTools $native;
	private static bool $executing = false;
	// Explicit allowlist; custom/SWS entity models are not generic page writes.
	private const PAGE_MODELS = [ 'wikitext', 'javascript', 'css', 'sanitized-css', 'json', 'Scribunto', 'SWSSchema' ];

	public function __construct( private readonly IContextSource $ctx ) {
		$this->db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$this->reviews = new OrderReviewStore( $this->db );
		$this->actor = $ctx->getAuthority()->getUser()->getId();
		$this->owner = ConnectionGate::owner( $ctx->getConfig(), $this->actor ) ?? 0;
		$connection = ConnectionGate::fromRequest( $ctx->getConfig(), $ctx->getAuthority(), $ctx->getRequest() );
		if ( !OrderAccess::allowed( $ctx->getAuthority() ) || !$this->owner || !$connection || (int)$connection->uaic_state !== ConnectionStore::ACTIVE || !$ctx->getRequest()->wasPosted() ) {
			throw new RuntimeException( 'An active approved connection is required.' );
		}
		$this->connection = $connection;
		$this->native = new NativeTools( $ctx );
	}

	public static function isExecuting(): bool { return self::$executing; }

	private static function uuid(): string {
		$b = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 15 ) | 64 );
		$b[8] = chr( ( ord( $b[8] ) & 63 ) | 128 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}

	private function row( ?int $id = null ): ?object {
		$q = $this->db->newSelectQueryBuilder()->select( '*' )->from( 'uai_order' );
		if ( $id !== null ) {
			$q->where( [ 'uaio_id' => $id ] );
		} else {
			$q->where( [ 'uaio_actor' => $this->actor, 'uaio_owner' => $this->owner ] )->andWhere( $this->db->expr( 'uaio_state', '!=', 'closed' ) )->andWhere(
				$this->db->expr( 'uaio_state', '!=', 'stopped' ) );
		}
		return $q->orderBy( 'uaio_id', 'DESC' )->limit( 1 )->forUpdate()->caller( __METHOD__ )->fetchRow() ?: null;
	}

	private function set( object $row, array $data ): void {
		$this->db->newUpdateQueryBuilder()->update( 'uai_order' )->set( $data + [ 'uaio_updated' => time() ] )
			->where( [ 'uaio_id' => (int)$row->uaio_id ] )
			->caller( __METHOD__ )->execute();
	}

	private function review( string $task, string $phase, string $text ): string {
		$id = self::uuid();
		$r = $this->reviews->create( $id, $this->owner, $this->actor, $task, $phase, $text );
		if ( !$r || isset( $r->blockingReview ) ) {
			throw new RuntimeException( 'A review is already active or could not be created.' );
		}
		return $id;
	}

	private function notify( object $row, string $state, string $text, ?string $review = null ): void {
		ConnectionGate::store()->saveProgress( $this->owner, $this->actor, $row->uaio_task, $state,
			mb_strcut( $text, 0, 480, 'UTF-8' ), $this->connection->uaic_id, $review );
	}

	private function sync( object $row ): object {
		return ( new OrderControl( $this->db ) )->syncLocked( $row );
	}

	private function view( object $row ): array {
		$plan = json_decode( $row->uaio_plan, true, 512, JSON_THROW_ON_ERROR );
		return [ 'orderId' => (int)$row->uaio_id, 'task' => $row->uaio_task, 'requesterId' => (int)$row->uaio_requester, 'assigneeId' => (int)$row->uaio_assignee, 'executorId' => (int)$row->uaio_actor, 'state' => $row->uaio_state,
			'next' => (int)$row->uaio_next, 'planned' => count( $plan ),
			'orderKind' => OrderLimits::kind( $plan ), 'provider' => $plan[0]['provider'] ?? null,
			'rplScopeComplete' => ( $plan[0]['provider'] ?? null ) === 'rpl' ? ( isset( $plan[0]['rplPlan'] ) ? $plan[0]['rplPlan']['index'] + count( $plan ) === $plan[0]['rplPlan']['total'] : ( $plan[count( $plan ) - 1]['rplRoot'] ?? false ) ) : null,
			'rplOverallPlan' => isset( $plan[0]['rplPlan'] ) ? [
				'id' => $plan[0]['rplPlan']['id'], 'total' => $plan[0]['rplPlan']['total'],
				'sectionStart' => $plan[0]['rplPlan']['index'], 'sectionEnd' => $plan[0]['rplPlan']['index'] + count( $plan )
			] : null,
			'results' => ( (int)$row->uaio_actor === $this->actor || OrderAccess::readableOrder( $this->ctx->getAuthority(), $row ) ) ? json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR ) : [],
			'approvalUrl' => SpecialPage::getTitleFor( 'UserAIOrderReview', $row->uaio_review )->getCanonicalURL() ];
	}

	/** Only expose the review belonging to this authenticated order/account. */
	private function currentReview( object $row ): ?object {
		$review = $this->reviews->find( $row->uaio_review, true );
		return $review && (int)$review->uaior_owner === (int)$row->uaio_owner &&
			(int)$review->uaior_actor === (int)$row->uaio_actor && $review->uaior_task === $row->uaio_task
			? $review : null;
	}

	private function statusView( object $row, ?int $offset = null, ?int $limit = null ): array {
		$review = $this->currentReview( $row );
		if ( !OrderAccess::readableOrder( $this->ctx->getAuthority(), $row ) ) { return array_replace( $this->view( $row ), [ 'results' => [], 'detailsRestricted' => true ] ); }
		return OrderLimits::project( $this->view( $row ), $offset, $limit ) + [
			'draft' => $row->uaio_draft,
			'review' => $review ? [
				'phase' => $review->uaior_phase, 'status' => $review->uaior_status,
				'decision' => $review->uaior_decision, 'feedback' => $review->uaior_feedback,
				'reportNote' => $review->uaior_phase === 'report' ? $review->uaior_note : null,
			] : null,
			'canRevise' => OrderControl::canRevise( $row, $review ),
			'canResume' => OrderControl::canResume( $row ),
			'canClose' => OrderControl::canClose( $row ),
		];
	}

	private function ensureTitle( string $title ): Title {
		$t = Title::newFromText( $title );
		if ( !$t || $t->isExternal() || $t->hasFragment() || str_contains( $title, '|' ) ||
			!$this->ctx->getAuthority()->authorizeRead( 'read', $t ) ) {
			throw new InvalidArgumentException( 'Invalid or unreadable local title.' );
		}
		return $t;
	}

	/** The approved model is part of the immutable plan. No content-model conversion. */
	private function checkModel( Title $title, array $item ): string {
		$model = $item['contentModel'] ?? 'wikitext';
		if ( !in_array( $model, self::PAGE_MODELS, true ) ||
			$title->getContentModel( IDBAccessObject::READ_LATEST ) !== $model ) {
			throw new InvalidArgumentException( 'The requested content model must match the page or namespace default.' );
		}
		if ( ( $model === 'sanitized-css' && !ExtensionRegistry::getInstance()->isLoaded( 'TemplateStyles' ) ) ||
			( $model === 'Scribunto' && !ExtensionRegistry::getInstance()->isLoaded( 'Scribunto' ) ) ) {
			throw new InvalidArgumentException( 'The required content handler extension is not loaded.' );
		}
		if ( $model === 'json' ) {
			// MediaWiki reformats JSON on save. Refuse native normalization that
			// changes tokens (e.g. duplicate keys or numeric precision) before approval.
			$content = new \MediaWiki\Content\JsonContent( $item['source'] );
			if ( !$content->isValid() || !self::sameSource( $model, $item['source'], $content->beautifyJSON() ) ) {
				throw new InvalidArgumentException( 'Invalid JSON or JSON that cannot round-trip without token changes; use lossless native JSON formatting.' );
			}
		}
		if ( $model === 'SWSSchema' ) {
			if ( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticWikiSchema' ) ||
				!class_exists( SchemaContentValidator::class ) || $title->getNamespace() !== SWSExtension::NS_SCHEMA ||
				!$this->ctx->getAuthority()->isAllowed( 'sws-schema-edit' ) ) {
				throw new InvalidArgumentException( 'SWS schema model or schema-edit permission unavailable.' );
			}
			$schema = json_decode( $item['source'], false, 512, JSON_THROW_ON_ERROR );
			if ( !is_object( $schema ) || !is_object( $schema->propertyDefinitions ?? null ) ||
				!SchemaContentValidator::newInstance()->validate( $item['source'] ) ||
				\AEWI\SWS\Domain\Schema\DuplicateFieldNumbers::find( $item['source'] ) !== [] ) {
				throw new InvalidArgumentException( 'Invalid SWS schema JSON.' );
			}
			if ( $item['action'] === 'create' && ( ( $schema->formatVersion ?? null ) !== 2 ||
				( $schema->id ?? null ) !== $title->getText() || !preg_match( '/^S[1-9][0-9]*$/D', $title->getText() ) ||
				!$this->ctx->getAuthority()->isAllowed( 'createpage' ) ) ) {
				throw new InvalidArgumentException( 'Schema creation requires a version-2 S ID matching the approved title and createpage permission.' );
			}
		}
		return $model;
	}

	/** Reserve using SWS's own identity service, only after the plan is approved and claimed. */
	private function reserveSchema( Title $title, int $orderId, int $index ): ?string {
		$extension = SWSExtension::getInstance();
		$registry = $extension->newIdentityRegistry();
		$owner = $extension->getIdentityOwner( $this->ctx->getAuthority() );
		$id = $registry->reserveForOwner( IdentityKind::Schema, "schema:uai-order-{$this->actor}-$orderId-$index", $owner );
		if ( $id->text !== $title->getText() || !$registry->canCreate( $id, $owner ) ) {
			return $id->text;
		}
		return null;
	}

	/** Compare valid JSON lexemes without losing precision or silently dropping duplicate keys.
	 * Decode string escapes only; preserve numbers, object/array order and duplicate keys.
	 */
	private static function jsonTokens( string $source ): array {
		json_decode( $source, false, 512, JSON_THROW_ON_ERROR );
		if ( preg_match_all( '~"(?:[^"\\\\]++|\\\\.)*+"|[^\s{}\[\],:"]++|[{}\[\],:]~s', $source, $matches ) === false ) {
			throw new InvalidArgumentException( 'Cannot compare JSON tokens.' );
		}
		return array_map( static fn ( string $token ) =>
			$token[0] === '"' ? [ json_decode( $token, false, 512, JSON_THROW_ON_ERROR ) ] : $token,
			$matches[0] );
	}

	/** Allow only native JSON formatting and MediaWiki line-ending normalization. */
	private static function sameSource( string $model, string $approved, mixed $actual ): bool {
		if ( !is_string( $actual ) ) { return false; }
		if ( $model === 'json' ) { return self::jsonTokens( $approved ) === self::jsonTokens( $actual ); }
		if ( $model !== 'SWSSchema' ) {
			// Compare against the approved source or precisely the native text normalization
			// performed by MediaWiki on save. Do not normalize the readback or accept other PST changes.
			return $approved === $actual || TextContent::normalizeLineEndings( $approved ) === $actual;
		}
		return json_encode( json_decode( $approved, false, 512, JSON_THROW_ON_ERROR ), JSON_THROW_ON_ERROR ) ===
			json_encode( json_decode( $actual, false, 512, JSON_THROW_ON_ERROR ), JSON_THROW_ON_ERROR );
	}


	/** Reproduce native signature PST on the exact approved wikitext with the
	 * authenticated user, target title and saved revision timestamp. Only an
	 * exact match is accepted; no fuzzy signature removal or arbitrary diff.
	 * Non-signature discrepancies still fail closed. */
	private function sameSignaturePst( Title $title, string $approved, mixed $actual, mixed $timestamp ): bool {
		if ( !is_string( $actual ) || !is_string( $timestamp ) || !str_contains( $approved, '~~~' ) ) {
			return false;
		}
		$services = MediaWikiServices::getInstance();
		$user = $this->ctx->getAuthority()->getUser();
		$options = ParserOptions::newFromUserAndLang( $user, $services->getContentLanguage() );
		$options->setTimestamp( wfTimestamp( TS::MW, $timestamp ) );
		$transformed = $services->getContentTransformer()->preSaveTransform(
			new WikitextContent( $approved ), $title, $user, $options
		);
		return $transformed instanceof WikitextContent &&
			self::sameSource( 'wikitext', $transformed->getText(), $actual );
	}

	private function plan( array $items ): array {
		if ( !$items || count( $items ) > OrderLimits::maximum( $items ) ) {
			throw new InvalidArgumentException( 'Provide 1–500 content changes or 1–5000 maintenance operations.' );
		}
		$seen = [];
		$maintenance = is_array( $items[0] ?? null ) && ( $items[0]['action'] ?? null ) === 'refresh-page-links';
		foreach ( $items as &$item ) {
			if ( !is_array( $item ) || !in_array( $item['action'] ?? '', [ 'create', 'update', 'refresh-page-links' ], true ) ||
				!is_string( $item['title'] ?? null ) || !is_string( $item['summary'] ?? null ) ||
				strlen( $item['summary'] ) > 255 || $maintenance !== ( $item['action'] === 'refresh-page-links' ) ) {
				throw new InvalidArgumentException( 'Invalid change or mixed content/maintenance plan.' );
			}
			$t = $this->ensureTitle( $item['title'] );
			$item['title'] = $t->getPrefixedText();
			if ( isset( $seen[$item['title']] ) ) {
				throw new InvalidArgumentException( 'Only one change per page.' );
			}
			$seen[$item['title']] = true;
			if ( $maintenance ) {
				if ( !$t->canExist() || !is_int( $item['pageId'] ?? null ) || $item['pageId'] < 1 ||
					!is_int( $item['baseRevisionId'] ?? null ) || $item['baseRevisionId'] < 1 ||
					array_diff( array_keys( $item ), [ 'action', 'title', 'summary', 'pageId', 'baseRevisionId' ] ) ) {
					throw new InvalidArgumentException( 'Refresh requires an existing explicit page identity and revision, without source or content model.' );
				}
				try {
					RefreshPageLinks::assertTarget( RefreshPageLinks::pageState( $t ), $item );
					RefreshPageLinks::assertReadableRevision( $this->ctx->getAuthority(), $item );
				} catch ( RuntimeException $e ) {
					throw new InvalidArgumentException( $e->getMessage() );
				}
				continue;
			}
			if ( !is_string( $item['source'] ?? null ) || strlen( $item['source'] ) > 500000 ||
				array_diff( array_keys( $item ), [ 'action', 'title', 'source', 'summary', 'baseRevisionId', 'contentModel' ] ) ) {
				throw new InvalidArgumentException( 'Invalid create/update change.' );
			}
			$this->checkModel( $t, $item );
			if ( $item['action'] === 'create' ) {
				if ( $t->exists() || isset( $item['baseRevisionId'] ) ) {
					throw new InvalidArgumentException( 'Create requires a missing page.' );
				}
			} elseif ( !is_int( $item['baseRevisionId'] ?? null ) || $item['baseRevisionId'] < 1 ||
				$t->getLatestRevID( IDBAccessObject::READ_LATEST ) !== $item['baseRevisionId'] ) {
				throw new InvalidArgumentException( 'Update requires the exact current revision.' );
			}
		}
		unset( $item );
		return $items;
	}

	public function invoke( string $operation, object $args ): array {
		$a = (array)$args;
		// Native writes are always performed under this request's OAuth authority.
		if ( $operation === 'order-run' ) {
			return $this->run( (int)( $a['orderId'] ?? 0 ) );
		}
		if ( $operation === 'order-run-package' ) {
			return $this->runPackage( (int)$a['orderId'], (int)$a['expectedNext'], (int)( $a['limit'] ?? 100 ) );
		}
		if ( $operation === 'refresh-page-links' ) {
			return $this->runPackage( (int)$a['orderId'], (int)$a['expectedNext'], 1, 'refresh-page-links' );
		}
		return $this->reviews->withOrderLock( function () use ( $operation, $a ) {
			$row = $this->row( isset( $a['orderId'] ) ? (int)$a['orderId'] : null );
			if ( $row ) {
				$row = $this->sync( $row );
			}
			if ( $operation === 'order-create' ) {
				$row = $this->row();
				if ( $row && !OrderControl::terminal( $row->uaio_state ) ) {
					return OrderLimits::project( $this->view( $row ) ) + [ 'created' => false ];
				}
				$draft = trim( $a['draft'] ?? '' );
				if ( $draft === '' || strlen( $draft ) > 262144 ) {
					throw new InvalidArgumentException( 'A draft is required.' );
				}
				$id = ConnectionGate::store()->nextOrderNumber();
				$task = 'Auftrag ' . $id;
				$review = $this->review( $task, 'draft', $draft );
				$this->db->newInsertQueryBuilder()->insertInto( 'uai_order' )->row( [
					'uaio_id' => $id, 'uaio_actor' => $this->actor, 'uaio_owner' => $this->owner,
					'uaio_requester' => $this->owner, 'uaio_assignee' => $this->actor,
					'uaio_task' => $task, 'uaio_state' => 'draft', 'uaio_review' => $review, 'uaio_draft' => $draft,
					'uaio_plan' => '[]', 'uaio_checkpoint' => '{}', 'uaio_results' => '[]', 'uaio_next' => 0, 'uaio_updated' => time(),
				] )->caller( __METHOD__ )->execute();
				$row = $this->row( $id );
				OrderEvents::record( $this->db, $task, $this->actor, 'create' );
				$this->notify( $row, 'draft', 'Auftragsentwurf zur Freigabe.', $review );
				return $this->view( $row ) + [ 'created' => true ];
			}
			if ( !$row ) {
				return [ 'state' => 'none' ];
			}
			if ( !in_array( $operation, [ 'order-status', 'order-stop', 'order-resume', 'order-close' ], true ) &&
				!( $operation === 'order-checkpoint' && !array_key_exists( 'data', $a ) ) &&
				( (int)$row->uaio_actor !== $this->actor || (int)$row->uaio_owner !== $this->owner ) ) {
				throw new RuntimeException( 'Only the current executor can edit or submit this order. Stop and resume to take over.' );
			}
			switch ( $operation ) {
				case 'order-status':
					return $this->statusView( $row, $a['resultOffset'] ?? null, $a['resultLimit'] ?? null );
				case 'order-revise':
					// Feedback is a request for a new approval, never permission to write.
					if ( !OrderControl::canRevise( $row, $this->currentReview( $row ) ) ) {
						return $this->statusView( $row ) + [ 'revised' => false, 'reason' => 'Only an annotated draft or feedback-stopped plan without attempted writes can be revised.' ];
					}
					$active = $this->row();
					if ( $active && (int)$active->uaio_id !== (int)$row->uaio_id && !OrderControl::terminal( $this->sync( $active )->uaio_state ) ) {
						return $this->statusView( $row ) + [ 'revised' => false, 'reason' => 'Another order is active.' ];
					}
					$draft = trim( $a['draft'] ?? '' );
					if ( $draft === '' || strlen( $draft ) > 262144 ) {
						throw new InvalidArgumentException( 'A complete revised draft is required.' );
					}
					$this->reviews->closeOrder( $this->owner, $this->actor, $row->uaio_task );
					RplIntegration::releaseClosed( $row );
					$review = $this->review( $row->uaio_task, 'draft', $draft );
					$this->set( $row, [
						'uaio_state' => 'draft', 'uaio_review' => $review, 'uaio_draft' => $draft,
						'uaio_plan' => '[]', 'uaio_checkpoint' => '{}',
					] );
					$row = $this->row( (int)$row->uaio_id );
					OrderEvents::record( $this->db, $row->uaio_task, $this->actor, 'revise' );
					$this->notify( $row, 'draft', 'Überarbeiteter Auftragsentwurf zur Freigabe.', $review );
					return $this->statusView( $row ) + [ 'revised' => true ];
				case 'order-checkpoint':
					if ( !OrderAccess::readableOrder( $this->ctx->getAuthority(), $row ) ) { throw new RuntimeException( 'Order details not readable.' ); }
					if ( array_key_exists( 'data', $a ) ) {
						if ( $row->uaio_state !== 'research' ) {
							throw new RuntimeException( 'Research phase not active.' );
						}
						$json = json_encode( $a['data'], JSON_THROW_ON_ERROR );
						if ( strlen( $json ) > 262144 ) { throw new InvalidArgumentException( 'Checkpoint exceeds 256 KiB.' ); }
						$this->set( $row, [ 'uaio_checkpoint' => $json ] );
						OrderEvents::record( $this->db, $row->uaio_task, $this->actor, 'checkpoint' );
						$this->notify( $row, 'running', 'Arbeitsstand gespeichert.' );
						$row = $this->row( (int)$row->uaio_id );
					}
					return $this->view( $row ) + [ 'data' => json_decode( $row->uaio_checkpoint, false, 512, JSON_THROW_ON_ERROR ) ];
				case 'order-submit':
				case 'order-submit-rpl':
					if ( $row->uaio_state !== 'research' ) { throw new RuntimeException( 'Draft approval required.' ); }
					if ( $operation === 'order-submit-rpl' ) {
						$selectionLimit = $a['selectionLimit'] ?? OrderLimits::MAINTENANCE;
						$previous = null;
						$requesterPlan = $a['requesterPlan'] ?? !isset( $a['scope'] );
						if ( $requesterPlan && isset( $a['continuationOrderId'] ) ) { throw new InvalidArgumentException( 'Choose one continuation source.' ); }
						if ( !$requesterPlan && !isset( $a['scope'] ) ) { throw new InvalidArgumentException( 'Scope required for a new plan.' ); }
						if ( isset( $a['continuationOrderId'] ) ) {
							$old = $this->row( $a['continuationOrderId'] );
							if ( !$old || (int)$old->uaio_actor !== $this->actor || (int)$old->uaio_owner !== $this->owner ||
								$this->sync( $old )->uaio_state !== 'closed' ) {
								throw new InvalidArgumentException( 'The previous RPL section must be permanently closed and belong to this account.' );
							}
							$results = json_decode( $old->uaio_results, true, 512, JSON_THROW_ON_ERROR );
							if ( count( $results ) !== (int)$old->uaio_next ) { throw new RuntimeException( 'Previous order progress is uncertain.' ); }
							$previous = [ 'order' => (int)$old->uaio_id, 'items' => json_decode( $old->uaio_plan, true, 512, JSON_THROW_ON_ERROR ), 'results' => $results ];
						}
						try { $selection = RplIntegration::plan( $this->ctx->getAuthority(), $this->ensureTitle( $a['title'] ),
							$a['scope'] ?? '', $a['allowPartial'] ?? false, $selectionLimit, (int)$row->uaio_id,
							$a['additionalRoots'] ?? [], $a['namespaceFilter'] ?? null, $a['categoryFilter'] ?? '', $previous,
							$requesterPlan ? $this->owner : null, $this->owner ); }
						catch ( \AEWI\RefreshPageLinks\BatchError $e ) { throw new InvalidArgumentException( wfMessage( $e->getMessage() )->text(), 0, $e ); }
						if ( !$selection['items'] && $selection['limitExceeded'] ) {
							return $this->statusView( $row ) + [ 'selectionLimit' => $selectionLimit,
								'partialSelectionAvailable' => true, 'selectionComplete' => false,
								'overallTotal' => $selection['total'] ?? null, 'overallRemaining' => $selection['remaining'] ?? null,
								'reason' => 'Selection exceeds the requested limit. Ask the supervisor whether to submit a partial plan of that size; do not set allowPartial without consent.' ];
						}
						if ( !$selection['items'] && ( $selection['remaining'] ?? null ) === 0 ) {
							return $this->statusView( $row ) + [ 'selectionComplete' => true, 'overallRemaining' => 0,
								'reason' => 'The saved RPL overall plan has already been completed.' ];
						}
						$plan = $selection['items'];
					} else {
						$plan = $this->plan( json_decode( json_encode( $a['changes'], JSON_THROW_ON_ERROR ), true, 512, JSON_THROW_ON_ERROR ) );
					}
					$maintenance = OrderLimits::kind( $plan ) === 'maintenance';
					$json = OrderLimits::report( $plan );
					$planMiB = $maintenance ? 4 : 2;
					if ( strlen( $json ) > $planMiB * 1024 * 1024 ) { throw new InvalidArgumentException( "Plan exceeds $planMiB MiB." ); }
					$review = $this->review( $row->uaio_task, 'fields', $json );
					$this->set( $row, [ 'uaio_state' => 'approval', 'uaio_plan' => $json, 'uaio_review' => $review ] );
					OrderEvents::record( $this->db, $row->uaio_task, $this->actor, 'submit' );
					$this->notify( $row, 'fields', OrderLimits::kind( $plan ) === 'maintenance' ? 'Wartungsauftrag zur Freigabe.' : 'Konkrete Änderungen zur Freigabe.', $review );
					break;
				case 'order-resume':
					return $this->resume( $row );
				case 'order-close':
					$closed = ( new OrderControl( $this->db ) )->close( (int)$row->uaio_id, $this->actor );
					return $this->statusView( $this->row( (int)$row->uaio_id ) ) + [ 'closed' => $closed ];
				case 'order-stop':
					( new OrderControl( $this->db ) )->stop( (int)$row->uaio_owner, (int)$row->uaio_actor, (int)$row->uaio_id, $this->actor );
					break;
				default: throw new InvalidArgumentException( 'Unknown order operation.' );
			}
			return OrderLimits::project( $this->view( $this->row( (int)$row->uaio_id ) ) );
		} );
	}

	private function resume( object $row ): array {
		if ( !OrderAccess::readableOrder( $this->ctx->getAuthority(), $row ) ) { throw new RuntimeException( 'Order details not readable.' ); }
		if ( !OrderControl::canResume( $row ) ) {
			return $this->statusView( $row ) + [ 'resumed' => false, 'reason' => 'No safe recorded checkpoint for resumption.' ];
		}
		$row = ( new OrderControl( $this->db ) )->resume(
			(int)$row->uaio_id, $this->owner, $this->actor, $this->actor, $this->ctx->getAuthority() );
		$phase = [ 'draft' => 'draft', 'approval' => 'fields', 'report' => 'completed' ][$row->uaio_state];
		$this->notify( $row, $phase, 'Wiederaufnahme zur Prüfung.', $row->uaio_review );
		return $this->statusView( $row );
	}

	/** Each claim and each outcome must commit before another approved edit starts.
	 * The ticket ensures that we do not commit an unrelated active transaction.
	 */
	private function runPackage( int $id, int $expectedNext, int $limit, ?string $requiredAction = null ): array {
		if ( $limit < 1 || $limit > 100 || $expectedNext < 0 || $expectedNext > OrderLimits::MAINTENANCE ) {
			throw new InvalidArgumentException( 'Invalid package bounds.' );
		}
		$provider = MediaWikiServices::getInstance()->getConnectionProvider();
		$ticket = $provider->getEmptyTransactionTicket( __METHOD__ );
		if ( $ticket === null ) {
			throw new RuntimeException( 'A package requires a clean primary transaction scope.' );
		}
		$commit = static function () use ( $provider, $ticket ): void {
			try {
				if ( !$provider->commitAndWaitForReplication( __METHOD__, $ticket, [ 'timeout' => 1 ] ) ) {
					throw new OrderCommitFailure( 'Package commit/replication could not be confirmed; inspect order status.' );
				}
			} catch ( \Throwable $e ) {
				throw new OrderCommitFailure( 'Package commit/replication could not be confirmed; inspect order status.', 0, $e );
			}
		};
		$started = hrtime( true );
		$next = $expectedNext;
		$processed = 0;
		$last = null;
		// The transport has a 20 s HTTP timeout. Do not start another edit once
		// 8 seconds have elapsed; a single slow edit may still run longer.
		do {
			if ( !OrderAccess::allowed( $this->ctx->getAuthority() ) ) { throw new RuntimeException( 'uai-editor required.' ); }
			$active = ConnectionGate::store()->get( $this->connection->uaic_id );
			if ( !$active || (int)$active->uaic_state !== ConnectionStore::ACTIVE ||
				(int)$active->uaic_owner !== $this->owner || (int)$active->uaic_actor !== $this->actor ) {
				throw new RuntimeException( 'The connection is no longer active; inspect order status after reconnecting.' );
			}
			$last = $this->run( $id, $next, $commit, $requiredAction );
			if ( (int)$last['next'] !== $next + 1 ) {
				// Wrong expected index or non-ready state: never start another write.
				break;
			}
			// A stale caller may observe another request's result. Only count
			// a claim completed by this invocation, not merely an advanced index.
			if ( !( $last['processedHere'] ?? false ) ) { break; }
			if ( !isset( $last['results'][$next] ) ) { break; }
			$next++;
			$processed++;
		} while ( $last['state'] === 'ready' && $processed < $limit &&
			hrtime( true ) - $started < 8000000000 );
		$last['confirmedTotal'] = count( array_filter( $last['results'], static fn ( $r ) => $r['status'] === 'confirmed' ) );
		$last['observedLaterTotal'] = count( array_filter( $last['results'], static fn ( $r ) => $r['status'] === 'observed-later' ) );
		$last['exceptionTotal'] = count( $last['results'] ) - $last['confirmedTotal'] - $last['observedLaterTotal'];
		// Earlier items may have acquired later evidence when the report was created.
		$last['results'] = array_slice( $last['results'], $expectedNext, $processed );
		unset( $last['processedHere'] );
		return $last + [ 'processedInPackage' => $processed,
			'elapsedMs' => (int)( ( hrtime( true ) - $started ) / 1000000 ) ];
	}

	private function run( int $id, ?int $expectedNext = null, ?callable $commit = null, ?string $requiredAction = null ): array {
		// Claim exactly one operation. An uncertain claim is never automatically repeated.
		$claim = $this->reviews->withOrderLock( function () use ( $id, $expectedNext, $commit, $requiredAction ) {
			$row = $this->row( $id );
			if ( !$row || !OrderAccess::allowed( $this->ctx->getAuthority() ) || (int)$row->uaio_actor !== $this->actor || (int)$row->uaio_owner !== $this->owner ) { throw new RuntimeException( 'Order or executor not authorized.' ); }
			$row = $this->sync( $row );
			if ( $row->uaio_state !== 'ready' || ( $expectedNext !== null && (int)$row->uaio_next !== $expectedNext ) ) {
				return [ 'view' => $this->view( $row ) ];
			}
			$approval = $this->reviews->find( $row->uaio_review, true, true );
			if ( !$approval || $approval->uaior_status !== 'approved' || $approval->uaior_phase !== 'fields' ||
				$approval->uaior_text !== $row->uaio_plan || (int)$approval->uaior_actor !== $this->actor || (int)$approval->uaior_owner !== $this->owner ) {
				throw new RuntimeException( 'The immutable plan has not been approved.' );
			}
			$plan = json_decode( $row->uaio_plan, true, 512, JSON_THROW_ON_ERROR );
			$index = (int)$row->uaio_next;
			if ( !isset( $plan[$index] ) ) { throw new RuntimeException( 'No pending operation.' ); }
			if ( $requiredAction !== null && $plan[$index]['action'] !== $requiredAction ) {
				throw new InvalidArgumentException( 'The next approved operation is not a link refresh.' );
			}
			if ( $plan[$index]['action'] === 'refresh-page-links' && $commit === null ) {
				throw new InvalidArgumentException( 'Use refresh-page-links or order-run-package for maintenance operations.' );
			}
			$this->set( $row, [ 'uaio_state' => 'executing' ] );
			OrderEvents::record( $this->db, $row->uaio_task, $this->actor, 'claim:' . $index );
			return [ 'row' => $row, 'item' => $plan[$index], 'count' => count( $plan ) ];
		} );
		if ( $commit !== null ) { $commit(); }
		if ( isset( $claim['view'] ) ) { return $claim['view']; }
		$row = $claim['row'];
		$item = $claim['item'];
		$index = (int)$row->uaio_next;
		$result = [ 'title' => $item['title'], 'status' => 'unconfirmed', 'userId' => $this->actor ];
		if ( $item['action'] === 'refresh-page-links' ) {
			$result += [ 'action' => 'refresh-page-links', 'pageId' => $item['pageId'],
				'baseRevisionId' => $item['baseRevisionId'], 'maintenanceStatus' => 'not-requested' ];
		}
		$stage = 'preflight';
		try {
			$t = $this->ensureTitle( $item['title'] );
			if ( $item['action'] === 'refresh-page-links' ) {
				RefreshPageLinks::assertReadableRevision( $this->ctx->getAuthority(), $item );
				if ( ( $item['provider'] ?? null ) === 'rpl' ) {
					$result['provider'] = 'rpl';
					if ( ( $item['rplRoot'] ?? false ) && !RplIntegration::rootAllowed(
						json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR ) ) ) {
						throw new OrderItemFailure( 'RPL root not requested: at least one related refresh was not confirmed.' );
					}
					self::$executing = true;
					RplIntegration::run( $this->native, $this->ctx, $t, $item, $commit, $result, $stage );
				} else {
					self::$executing = true;
					RefreshPageLinks::run( $this->native, $t, $item, $this->ctx->getAuthority()->getUser()->getName(),
						$commit, $result, $stage );
				}
			} else {
				$model = $this->checkModel( $t, $item );
				if ( $model !== 'wikitext' ) { $result['contentModel'] = $model; }
				if ( $item['action'] === 'create' && $t->exists( IDBAccessObject::READ_LATEST ) ) {
					throw new OrderItemFailure( 'Target now exists.' );
				}
				if ( $item['action'] === 'update' && $t->getLatestRevID( IDBAccessObject::READ_LATEST ) !== $item['baseRevisionId'] ) {
					throw new OrderItemFailure( 'Base revision changed after approval.' );
				}
				if ( $model === 'SWSSchema' && $item['action'] === 'create' ) {
					$stage = 'schema-reservation';
					$otherId = $this->reserveSchema( $t, $id, $index );
					if ( $otherId !== null ) {
						$result['allocatedSchemaId'] = $otherId;
						$result['reason'] = 'SWS did not reserve the approved schema ID; no page was written.';
						throw new OrderItemFailure( $result['reason'] );
					}
				}
				// Native edit API enforces the same account's grants, rights, edit filters and rate limits.
				$token = $this->ctx->getRequest()->getSession()->getToken()->toString();
				self::$executing = true;
				$stage = 'edit';
				$response = $this->native->api( [ 'action' => 'edit', 'title' => $item['title'], 'text' => $item['source'],
					'contentmodel' => $model, 'summary' => $item['summary'], 'token' => $token, 'assert' => 'user',
					'assertuser' => $this->ctx->getAuthority()->getUser()->getName() ] +
					( $item['action'] === 'create' ? [ 'createonly' => 1 ] :
						[ 'nocreate' => 1, 'baserevid' => $item['baseRevisionId'] ] ), true );
				if ( ( $response->edit->result ?? '' ) === 'Success' ) {
					$stage = 'readback';
					$read = $this->native->invoke( 'get-page', (object)[ 'title' => $item['title'] ] );
					if ( $read->status !== 'ok' ) {
						$result['reason'] = 'Native readback returned ' . $read->status . '; inspect the page before any retry.';
						throw new OrderItemFailure( $result['reason'] );
					}
					$rv = $read->revisions[0] ?? null;
					$source = $rv->slots->main->{'*'} ?? $rv->slots->main->content ?? null;
					$result['revisionId'] = $rv->revid ?? null;
					$revisionMatches = ( $read->contentmodel ?? null ) === $model &&
						( $rv->revid ?? null ) === ( $response->edit->newrevid ??
							( !empty( $response->edit->nochange ) && $item['action'] === 'update' ? $item['baseRevisionId'] : null ) );
					$sourceMatches = $revisionMatches && self::sameSource( $model, $item['source'], $source );
					if ( $revisionMatches && !$sourceMatches && $model === 'wikitext' && empty( $response->edit->nochange ) &&
						$this->sameSignaturePst( $t, $item['source'], $source, $rv->timestamp ?? null ) ) {
						$sourceMatches = true;
						$result['nativePreSaveTransform'] = 'signature';
					}
					$result['status'] = $sourceMatches ? 'confirmed' : 'unconfirmed';
					if ( $result['status'] !== 'confirmed' ) {
						$result['reason'] = 'Native edit succeeded but readback differs from the approved change; inspect separately.';
						$result['stage'] = 'readback';
						$result['continueAllowed'] = true;
					}
				}
			}
		} catch ( OrderCommitFailure | \Wikimedia\Rdbms\DBError $e ) {
			// Do not consume an index whose outcome or durability is unknown.
			throw $e;
		} catch ( \Throwable $e ) {
			// Never infer whether a failed API call changed the wiki.
			$result['status'] = 'unconfirmed';
			$result['reason'] ??= $item['action'] === 'refresh-page-links' ?
				( $stage === 'preflight' ? 'Maintenance preflight failed; no refresh requested.' :
					'Native maintenance or readback failed; inspect the page before any retry.' ) :
				'Native edit or readback failed; inspect the page before any retry.';
			$result['stage'] = $stage;
			if ( $e instanceof NativeApiFailure ) {
				$result['mediaWikiDiagnostics'] = $e->diagnostics;
			}
			if ( $e instanceof OrderItemFailure ||
				( $stage === 'preflight' && $e instanceof InvalidArgumentException ) ||
				( $e instanceof NativeApiFailure && in_array( $stage, [ 'edit', 'refresh-request' ], true ) &&
					OrderOutcome::localApiFailure( $e->diagnostics ) ) ) {
				$result['continueAllowed'] = true;
				if ( $stage === 'preflight' ) {
					$result['status'] = 'skipped';
					$result['reason'] = $e->getMessage();
				}
			}
		} finally { self::$executing = false; }
		if ( $claim['count'] > OrderLimits::CONTENT ) { $result = OrderLimits::boundedResult( $result ); }
		$view = $this->reviews->withOrderLock( function () use ( $row, $index, $result, $claim ) {
			$latest = $this->row( (int)$row->uaio_id );
			if ( !in_array( $latest->uaio_state, [ 'executing', 'stop-requested' ], true ) || (int)$latest->uaio_next !== $index ) {
				throw new RuntimeException( 'Order claim changed.' );
			}
			$results = json_decode( $row->uaio_results, true, 512, JSON_THROW_ON_ERROR );
			$results[] = $result;
			$next = $index + 1;
			$values = [ 'uaio_next' => $next, 'uaio_results' => json_encode( $results, JSON_THROW_ON_ERROR ), 'uaio_state' => OrderOutcome::continuable( $result ) ? 'ready' : 'halted' ];
			if ( $latest->uaio_state === 'stop-requested' ) {
				// Record the in-flight write's actual outcome, but never start another one.
				$values['uaio_state'] = 'stopped';
			} elseif ( $next === $claim['count'] ) {
				$results = RefreshPageLinks::reconcile( $results, $this->ctx->getAuthority() );
				RplIntegration::finish( $this->ctx->getAuthority(), (int)$row->uaio_id,
					json_decode( $row->uaio_plan, true, 512, JSON_THROW_ON_ERROR ), $results );
				$values['uaio_results'] = json_encode( $results, JSON_THROW_ON_ERROR );
				$report = OrderLimits::report( $results );
				$this->reviews->closeOrder( $this->owner, $this->actor, $row->uaio_task );
				$review = $this->review( $row->uaio_task, 'report', $report );
				$values += [ 'uaio_review' => $review ];
				$values['uaio_state'] = 'report';
				$this->notify( $row, 'completed', 'Abschlussbericht zur Prüfung.', $review );
			} else {
				$this->notify( $row, OrderOutcome::continuable( $result ) ? 'running' : 'paused',
					"$next / {$claim['count']} Änderungen verarbeitet." );
			}
			$this->set( $latest, $values );
			OrderEvents::record( $this->db, $row->uaio_task, $this->actor, 'result:' . $index );
			return $this->view( $this->row( (int)$row->uaio_id ) );
		} );
		if ( $commit !== null ) {
			$commit();
			$view['processedHere'] = true;
		}
		return $view;
	}
}
