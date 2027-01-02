<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use ApiBase;
use MediaWiki\Config\Config;
use MediaWiki\Permissions\Authority;
use MediaWiki\SpecialPage\SpecialPage;
use InvalidArgumentException;
use JsonException;
use OverflowException;
use AEWI\SWS\Application\SubjectSummaries\InvalidSubjectSummaryCursorException;
use AEWI\SWS\Domain\Page\PageId;
use AEWI\SWS\Domain\Schema\SchemaName;
use AEWI\SWS\Presentation\RestGetSchemaPresenter;
use MediaWiki\Title\TitleValue;
use MediaWiki\Content\TextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\Registration\ExtensionRegistry;
use AEWI\SWS\Presentation\RestGetSubjectPresenter;
use AEWI\SWS\Presentation\RestGetPageSubjectsPresenter;
use AEWI\SWS\SWSExtension;

final class ApiUserAI extends ApiBase {
	private const SCHEMA_OPERATIONS = [ 'schemas', 'schema', 'query-entities', 'backend-capabilities' ];
	public const HANDSHAKE = [ 'connection-identity', 'connection-request', 'connection-claim' ];
	private const REVIEW_OPERATIONS = [ 'order-review-create', 'order-review-status', 'order-review-stop' ];
	private const VERSION = 1;
	private const INSPECTION_OPERATIONS = [ 'site-info', 'template-data', 'native-tool', 'order-tool' ];
	private const TOPICS = [ 'overview', 'sws', 'query', 'editing', 'authentication', 'backends', 'search', 'wikitext', 'workflow' ];

	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$config = $this->getConfig();
		$authority = $this->getAuthority();
		$id = $authority->getUser()->getId();
		if ( !self::isAuthorized( $config, $authority ) ) {
			$this->dieWithError( 'userai-denied', 'userai-denied', AccessPolicy::stop( 'authorization' ) );
		}

		$params = $this->extractRequestParams();
		if ( in_array( $params['operation'], self::HANDSHAKE, true ) ) {
			$reply = $this->handshake( $params['operation'] );
			$this->getResult()->addValue( null, $this->getModuleName(), $reply );
			return;
		}
		if ( !ConnectionGate::permits( $config, $authority, $this->getRequest() ) ) {
			$this->dieWithError( 'userai-connection-required', 'userai-connection-required', AccessPolicy::stop( 'approval-required' ) );
		}
		if ( in_array( $params['operation'], [ 'order-review-create', 'order-review-status', 'order-review-stop', 'next-order-number', 'clear-reviewed-report', 'save-progress' ], true ) ) {
			$this->dieWithError( 'userai-denied', 'userai-denied', AccessPolicy::stop( 'authorization' ) );
		}
		$hasSws = ExtensionRegistry::getInstance()->isLoaded( 'SemanticWikiSchema' );
		$needsGroup = in_array( $params['operation'], [ 'context', 'catalog', 'order-tool' ], true ) ||
			( $params['operation'] === 'native-tool' && in_array( $params['toolname'] ?? '', [ 'get-order-log', 'sws-get-upgrade-status', 'rpl-get-plan-status' ], true ) );
		$canManage = $needsGroup && OrderAccess::allowed( $authority );
		if ( !$canManage && ( $params['operation'] === 'order-tool' || ( $params['operation'] === 'native-tool' && in_array( $params['toolname'] ?? '', [ 'get-order-log', 'sws-get-upgrade-status', 'rpl-get-plan-status' ], true ) ) ) ) {
			$this->dieWithError( 'userai-editor-required', 'userai-editor-required', AccessPolicy::stop( 'authorization' ) );
		}
		switch ( $params['operation'] ) {
			case 'order-review-create':
			case 'order-review-status':
			case 'order-review-stop':
				$reply = $this->orderReview( $params );
				break;
			case 'next-order-number':
			case 'clear-reviewed-report':
			case 'save-progress':
				$connection = ConnectionGate::fromRequest( $config, $authority, $this->getRequest() );
				if ( !$this->getRequest()->wasPosted() || !$connection ||
					(int)$connection->uaic_state !== ConnectionStore::ACTIVE
				) {
					$this->dieWithError( 'userai-connection-required', 'userai-connection-required', AccessPolicy::stop( 'approval-required' ) );
				}
				if ( $params['operation'] === 'next-order-number' ) {
					$reply = [ 'version' => self::VERSION, 'number' => ConnectionGate::store()->nextOrderNumber(),
						'user' => $authority->getUser()->getName() ];
					break;
				}
				$task = trim( $params['task'] ?? '' );
				$token = $params['reporttoken'] ?? null;
				if ( $token !== null && !preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $token ) ) {
					$this->dieWithError( 'userai-progress-invalid', 'userai-progress-invalid' );
				}
				if ( $params['operation'] === 'clear-reviewed-report' ) {
					if ( $task === '' || $token === null ) {
						$this->dieWithError( 'userai-progress-invalid', 'userai-progress-invalid' );
					}
					$reply = [ 'version' => self::VERSION, 'cleared' => ConnectionGate::store()->clearReviewedReport(
						(int)$connection->uaic_owner, $id, $task, $token, $params['summary'] ?? null
					) ];
					break;
				}
				$summary = trim( $params['summary'] ?? '' );
				$status = $params['status'] ?? '';
				if ( $task === '' || strlen( $task ) > 120 || strlen( $summary ) > 480 || $status === '' ) {
					$this->dieWithError( 'userai-progress-invalid', 'userai-progress-invalid' );
				}
				$updated = ConnectionGate::store()->saveProgress(
					(int)$connection->uaic_owner, $id, $task, $status, $summary, $connection->uaic_id, $token
				);
				$reply = [ 'version' => self::VERSION, 'updatedAt' => $updated ];
				break;
			case 'context':
				$externalResearchAllowed = $config->get( 'UserAIAllowExternalResearch' ) === true;
				$reply = [
					'version' => self::VERSION,
					'actorId' => $id,
					'progressEnabled' => $config->get( 'UserAIRequireConnectionApproval' ),
					'wikiOrderReview' => $canManage && $config->get( 'UserAIRequireConnectionApproval' ),
					'orderDraftIntro' => true,
					'namespaceEntityScan' => $hasSws,
					'catalogVersion' => 1,
					'searchNamespaces' => array_values( array_intersect(
						MediaWikiServices::getInstance()->getSearchEngineConfig()->defaultNamespaces(),
						array_keys( MediaWikiServices::getInstance()->getSearchEngineConfig()->searchableNamespaces() )
					) ),
					'helpTopics' => self::TOPICS,
					'profile' => $this->readProfile( $hasSws ),
					'tools' => array_map( static fn ( $t ) => [
						'name' => $t->name, 'readOnly' => $t->annotations->readOnlyHint ?? false
					], json_decode( ToolCatalog::read( $hasSws, $canManage ), false, 512, JSON_THROW_ON_ERROR )->tools ),
					'accessPolicy' => AccessPolicy::forExternalResearch( $externalResearchAllowed ),
					'failurePolicy' => AccessPolicy::stopPolicy(),
					'externalResearchAllowed' => $externalResearchAllowed,
					'sourcePolicy' => $config->get( 'UserAISourcePolicy' ) ??
						'Combine wiki full-text search, categories and structured data as appropriate. Cite the wiki pages or entities used. Verify known candidates directly when indexes may lag.',
					'operations' => $hasSws ? [ 'context', 'help', 'catalog', 'profile-template', ...self::INSPECTION_OPERATIONS, 'subject', 'page-subjects', 'page-entity-presence', ...( ClassificationReader::available() ? [ 'classifications' ] : [] ), ...self::SCHEMA_OPERATIONS ] : [ 'context', 'help', 'catalog', 'profile-template', ...self::INSPECTION_OPERATIONS ],
				];
				if ( !$canManage ) { $reply['operations'] = array_values( array_diff( $reply['operations'], [ 'order-tool' ] ) ); }
				if ( $params['toolcatalog'] ) {
					$reply['toolCatalog'] = ToolCatalog::read( $hasSws, $canManage, true );
				}
				break;
			case 'native-tool':
			case 'order-tool':
				try {
					$args = json_decode( $params['toolargs'] ?? '{}', false, 512, JSON_THROW_ON_ERROR );
					if ( !is_object( $args ) ) { throw new \InvalidArgumentException( 'Arguments must be an object.' ); }
					$name = $params['toolname'] ?? '';
					if ( $params['operation'] === 'native-tool' ) {
						$data = ( new NativeTools( $this->getContext() ) )->invoke( $name, $args );
					} else {
						$definitions = json_decode( ToolCatalog::read( $hasSws, $canManage ), false, 512, JSON_THROW_ON_ERROR )->tools;
						$definition = null;
						foreach ( $definitions as $candidate ) {
							if ( $candidate->name === $name && ( $candidate->calls[0]->operation ?? '' ) === 'order-tool' ) { $definition = $candidate; break; }
						}
						if ( !$definition ) { throw new ToolUnavailable(); }
						NativeTools::validate( $definition->inputSchema, $args );
						$data = ( new OrderEngine( $this->getContext() ) )->invoke( $name, $args );
						if ( in_array( $name, [ 'order-run', 'order-run-package', 'refresh-page-links' ], true ) &&
							is_array( $data ) ) {
							$last = !empty( $data['results'] ) ? end( $data['results'] ) : null;
							if ( in_array( $data['state'] ?? '', [ 'halted', 'stop-requested' ], true ) ||
								( is_array( $last ) && !OrderOutcome::continuable( $last ) ) ) {
								$data += AccessPolicy::stop( 'order-paused' );
							}
						}
					}
				} catch ( ToolUnavailable $e ) {
					$this->dieWithError( 'userai-tool-unavailable', 'userai-tool-unavailable', AccessPolicy::stop( 'tool-unavailable' ) );
				} catch ( \InvalidArgumentException | \JsonException $e ) {
					$this->dieWithError( [ 'userai-badparams', $e->getMessage() ], 'badparams' );
				} catch ( RplStatusFailure $e ) {
					if ( $params['operation'] === 'native-tool' && $name === 'rpl-get-plan-status' ) {
						$this->dieWithError( [ 'userai-rpl-status-error', $e->reason, $e->getMessage() ],
							'userai-rpl-status-error', AccessPolicy::stop( 'technical-failure' ) );
					}
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				} catch ( NativeApiFailure $e ) {
					$this->dieWithError( 'userai-native-error', 'userai-native-error',
						AccessPolicy::stop( 'native-error' ) + [ 'mediaWikiDiagnostics' => $e->diagnostics ] );
				} catch ( \RuntimeException ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [ 'version' => self::VERSION, 'data' => json_encode( $data, JSON_THROW_ON_ERROR ) ];
				break;
			case 'site-info':
			case 'template-data':
				$inspection = new WikiInspection( $this->getContext() );
				try {
					$data = $params['operation'] === 'site-info' ? $inspection->siteInfo() :
						$inspection->templateData( $params['templatetitle'] ?? '', $params['templatelanguage'] ?? null );
				} catch ( InvalidArgumentException $exception ) {
					$this->dieWithError( [ 'apierror-badparams', $exception->getMessage() ], 'badparams' );
				} catch ( \RuntimeException ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [ 'version' => self::VERSION, 'data' => json_encode( $data, JSON_THROW_ON_ERROR ) ];
				break;
			case 'catalog':
				$reply = [ 'version' => self::VERSION, 'data' => ToolCatalog::read( $hasSws, $canManage ) ];
				break;
			case 'profile-template':
				$text = file_get_contents( dirname( __DIR__ ) . '/help/profile.wikitext' );
				if ( $text === false ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [ 'version' => self::VERSION, 'text' => $text ];
				break;
			case 'help':
				$topic = $params['topic'];
				$text = file_get_contents( dirname( __DIR__ ) . '/help/' . $topic . '.md' );
				if ( $text === false ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [ 'topic' => $topic, 'text' => $text, 'version' => self::VERSION ];
				break;
			case 'page-subjects':
				if ( !$hasSws || !isset( $params['pageid'] ) ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$presenter = new RestGetPageSubjectsPresenter();
				SWSExtension::getInstance()->newGetPageSubjectsQuery( $presenter, $authority )->execute( $params['pageid'] );
				$reply = [ 'version' => self::VERSION, 'data' => json_encode( $presenter->getJsonArray(), JSON_THROW_ON_ERROR ) ];
				break;
			case 'classifications':
				if ( !$hasSws || !ClassificationReader::available() ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				try {
					$data = ( new ClassificationReader() )->read( $authority, $params );
				} catch ( InvalidArgumentException $exception ) {
					$this->dieWithError( [ 'apierror-badparams', $exception->getMessage() ], 'badparams' );
				}
				if ( $data === null ) {
					$this->dieWithError( 'apierror-missingtitle', 'missingtitle' );
				}
				$reply = [ 'version' => self::VERSION, 'data' => json_encode( $data, JSON_THROW_ON_ERROR ) ];
				break;
			case 'page-entity-presence':
				if ( !$hasSws ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [
					'version' => self::VERSION,
					'data' => json_encode( (object)$this->pageEntityPresence( $params['entitypageids'] ?? '' ), JSON_THROW_ON_ERROR ),
				];
				break;
			case 'schemas':
			case 'schema':
				if ( !$hasSws ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$data = $params['operation'] === 'schemas'
					? $this->listSchemas( $params['cursor'] ?? '' )
					: $this->readSchema( $params['name'] ?? '' );
				$reply = [ 'version' => self::VERSION, 'data' => $data ];
				break;
			case 'backend-capabilities':
				if ( !$hasSws ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [
					'version' => self::VERSION,
					'cypher' => ToolCatalog::backendConfigured( 'cypher' ) ? 'configured' : 'not-configured',
					'sparql' => ToolCatalog::backendConfigured( 'sparql' ) ? 'configured' : 'not-configured',
				];
				break;
			case 'query-entities':
				if ( !$hasSws ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = [
					'version' => self::VERSION,
					'data' => json_encode( $this->queryEntities( $params['entityquery'] ?? '' ), JSON_THROW_ON_ERROR ),
				];
				break;
			case 'subject':
				if ( !$hasSws ) {
					$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
				}
				$reply = $this->readSubject( $params['id'] ?? '' );
				break;
		}

		if ( !$this->getResult()->addValue( null, $this->getModuleName(), $reply ) ) {
			$this->dieWithError( 'userai-unavailable', 'userai-unavailable', AccessPolicy::stop( 'technical-failure' ) );
		}
	}

	private function orderReview( array $params ): array {
		$request = $this->getRequest();
		$connection = ConnectionGate::fromRequest( $this->getConfig(), $this->getAuthority(), $request );
		if ( !$request->wasPosted() || !$connection || (int)$connection->uaic_state !== ConnectionStore::ACTIVE ) {
			$this->dieWithError( 'userai-connection-required', 'userai-connection-required', AccessPolicy::stop( 'approval-required' ) );
		}
		$id = $params['id'] ?? '';
		$owner = (int)$connection->uaic_owner;
		$actor = (int)$connection->uaic_actor;
		$store = ConnectionGate::reviews();
		if ( $params['operation'] === 'order-review-create' ) {
			$task = trim( $params['task'] ?? '' );
			$text = $params['reviewtext'] ?? '';
			$phase = $params['reviewphase'] ?? '';
			if ( !OrderReviewStore::validId( $id ) || $task === '' || strlen( $task ) > 120 ||
				trim( $text ) === '' || strlen( $text ) > 2 * 1024 * 1024 || !in_array( $phase, OrderReviewStore::PHASES, true ) ) {
				$this->dieWithError( 'userai-progress-invalid', 'userai-progress-invalid' );
			}
			if ( $phase === 'draft' ) {
				$text = $this->orderDraftReviewText( $text, trim( $params['reviewdraftreason'] ?? '' ) );
				if ( strlen( $text ) > 2 * 1024 * 1024 ) {
					$this->dieWithError( 'userai-progress-invalid', 'userai-progress-invalid' );
				}
			}
			$row = $store->create( $id, $owner, $actor, $task, $phase, $text );
			if ( isset( $row->blockingReview ) ) {
				$blocking = $row->blockingReview;
				return [
					'version' => self::VERSION,
					'status' => 'blocked',
					'task' => $blocking->uaior_task,
					'approvalUrl' => SpecialPage::getTitleFor( 'UserAIOrderReview', $blocking->uaior_id )->getCanonicalURL(),
				];
			}
			if ( !$row ) {
				$this->dieWithError( 'userai-order-review-unavailable', 'userai-order-review-unavailable' );
			}
		} else {
			$row = $store->find( $id );
		}
		if ( !$row || (int)$row->uaior_owner !== $owner || (int)$row->uaior_actor !== $actor ) {
			return [ 'version' => self::VERSION, 'status' => 'expired' ];
		}
		if ( $params['operation'] === 'order-review-stop' ) {
			$store->stop( $row );
			$row = $store->find( $id );
			if ( !$row ) {
				return [ 'version' => self::VERSION, 'status' => 'expired' ];
			}
		}
		return [
			'version' => self::VERSION,
			'status' => $row->uaior_status,
			'feedback' => $row->uaior_feedback,
			'expiresAt' => $row->uaior_status === 'pending' && $row->uaior_phase !== 'report' ? (int)$row->uaior_expires : null,
			'approvalUrl' => SpecialPage::getTitleFor( 'UserAIOrderReview', $id )->getCanonicalURL(),
		];
	}

	private function handshake( string $operation ): array {
		$config = $this->getConfig();
		$request = $this->getRequest();
		$actor = $this->getUser()->getId();
		$owner = ConnectionGate::owner( $config, $actor );
		$identity = ConnectionGate::oauthIdentity( $request );
		if ( !$request->wasPosted() || !$config->get( 'UserAIRequireConnectionApproval' ) || $owner === null || $identity === null ) {
			$this->dieWithError( 'userai-denied', 'userai-denied', AccessPolicy::stop( 'authorization' ) );
		}
		if ( $operation === 'connection-identity' ) {
			return [ 'version' => self::VERSION, 'actorId' => $actor ];
		}
		$store = ConnectionGate::store();
		if ( $operation === 'connection-request' ) {
			if ( $this->getUser()->pingLimiter( 'userai-connection' ) ) {
				$this->dieWithError( 'apierror-ratelimited', 'ratelimited' );
			}
			$store->removeExpired();
			$identity['name'] = ConnectionGate::applicationName( $identity['consumer'] );
			$row = $store->create( $owner, $actor, $identity );
			return [
				'version' => self::VERSION,
				'expiresAt' => $row['expiresAt'],
					'code' => substr( $row['id'], -8 ),
				'connectionProof' => $row['secret'],
				'approvalUrl' => SpecialPage::getTitleFor( 'UserAIConnection', $row['id'] )->getCanonicalURL(),
			];
		}

		$connection = ConnectionGate::fromRequest( $config, $this->getAuthority(), $request );
		if ( $connection === null || (int)$connection->uaic_state === ConnectionStore::CLOSED ) {
			return [ 'version' => self::VERSION, 'status' => 'closed' ];
		}
		$state = (int)$connection->uaic_state;
		if ( $state === ConnectionStore::APPROVED ) {
			$expires = ConnectionStore::activeExpiration(
				time(),
				$config->get( 'UserAIConnectionLifetimeHours' )
			);
			if ( $store->change( $connection, ConnectionStore::ACTIVE, $expires ) ) {
				return [ 'version' => self::VERSION, 'status' => 'active', 'expiresAt' => $expires ];
			}
			$connection = $store->get( $connection->uaic_id );
			$state = (int)( $connection->uaic_state ?? ConnectionStore::CLOSED );
		}
		return match ( $state ) {
			ConnectionStore::ACTIVE => [ 'version' => self::VERSION, 'status' => 'active', 'expiresAt' => (int)$connection->uaic_expires ],
			ConnectionStore::PENDING => [ 'version' => self::VERSION, 'status' => 'pending', 'expiresAt' => (int)$connection->uaic_expires ],
			default => [ 'version' => self::VERSION, 'status' => 'closed' ],
		};
	}

	private static function restTools(): array {
		$tools = [];
		foreach ( RestOperation::OPERATIONS as $operation => [ $name, $readOnly, $factory ] ) {
			if ( !method_exists( SWSExtension::class, $factory ) ) {
				continue;
			}
			$tools[] = [ 'name' => $name, 'operation' => $operation, 'readOnly' => $readOnly, 'transport' => 'rest' ];
		}
		return $tools;
	}

	public static function isAuthorized( Config $config, Authority $authority ): bool {
		return $authority->getUser()->isRegistered()
			&& $config->get( 'UserAIEnabled' )
			&& self::isAssignedAssistant( $authority->getUser()->getId(), $config->get( 'UserAIAssistants' ) )
			&& $authority->isAllowed( 'read' );
	}

	public static function isAssignedAssistant( int $userId, array $assignments ): bool {
		$seen = [];
		foreach ( $assignments as $owner => $assistant ) {
			if ( !is_int( $owner ) || $owner < 1 || !is_int( $assistant ) ||
				$assistant < 1 || $assistant === $owner || isset( $seen[$assistant] ) ||
				array_key_exists( $assistant, $assignments )
			) {
				return false;
			}
			$seen[$assistant] = true;
		}
		return isset( $seen[$userId] );
	}

	private function readProfile( bool $hasSws ): array {
		$authority = $this->getAuthority();
		$title = Title::makeTitleSafe( NS_USER, $authority->getUser()->getName() . '/profil' );
		if ( !$title || !$authority->authorizeRead( 'read', $title ) ) {
			return [ 'status' => 'unavailable' ];
		}
		$result = [ 'status' => 'unavailable', 'title' => $title->getPrefixedText() ];
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle( $title );
		if ( !$revision ) {
			return $result + [ 'reason' => 'Profile revision is missing.' ];
		}
		if ( $hasSws && !SWSExtension::getInstance()->getRevisionPolicy()->revisionIsReadableBy( $revision, $authority ) ) {
			return $result;
		}
		$content = $revision->getContent( 'main', RevisionRecord::FOR_THIS_USER, $authority );
		if ( !$content instanceof TextContent || $content->isRedirect() ) {
			return $result;
		}
		$text = $content->getText();
		return [
			'status' => 'loaded',
			'title' => $title->getPrefixedText(),
			'revisionId' => $revision->getId(),
			'text' => mb_substr( $text, 0, 16000 ),
			'truncated' => mb_strlen( $text ) > 16000,
		];
	}

	private function listSchemas( string $cursor ): string {
		if ( $cursor !== '' && !ctype_digit( $cursor ) ) {
			$this->dieWithError( 'userai-invalid-cursor', 'userai-invalid-cursor' );
		}

		$sws = SWSExtension::getInstance();
		$lookup = $sws->getSchemaLookup();
		$page = ( new SchemaPagination() )->buildPage(
			$sws->getSchemaNameLookup()->getReadableSchemaNames( (int)$cursor ),
			50,
			static function ( TitleValue $title ) use ( $lookup ): ?array {
				try {
					$name = new SchemaName( $title->getText() );
				} catch ( InvalidArgumentException ) {
					return null;
				}
				$schema = $lookup->getSchema( $name );
				if ( $schema === null ) {
					return null;
				}
				$id = $schema->getId();
				return [
					'name' => $schema->getName()->getText(),
					...( $id === null ? [] : [ 'id' => $id->text ] + $schema->getIdentity()->toJson() ),
					'description' => $schema->getDescription(),
					'propertyCount' => count( $schema->getAllProperties()->asMap() ),
					'subjectsAreDependent' => $schema->subjectsAreDependent(),
				];
			}
		);
		return json_encode( [ 'schemas' => $page['items'], 'nextCursor' => $page['nextCursor'] ], JSON_THROW_ON_ERROR );
	}

	private function readSchema( string $name ): string {
		try {
			$presenter = new RestGetSchemaPresenter();
			SWSExtension::getInstance()->newGetSchemaQuery( $presenter )->execute( $name );
			return $presenter->getJson();
		} catch ( InvalidArgumentException ) {
			return '{"schema":null}';
		}
	}

	private function queryEntities( string $payload ): array {
		try {
			if ( strlen( $payload ) > 32000 ) {
				throw new InvalidArgumentException();
			}
			$query = json_decode( $payload, true, 32, JSON_THROW_ON_ERROR );
			if ( !is_array( $query ) ) {
				throw new InvalidArgumentException();
			}
			EntitySearch::validate( $query );
			$schema = json_decode( $this->readSchema( $query['schema'] ), false, 512, JSON_THROW_ON_ERROR )->schema;
			if ( $schema === null ) {
				return [ 'error' => 'schema-not-found' ];
			}
			$error = EntitySearch::resolveFields( $query, (array)( $schema->propertyDefinitions ?? [] ) );
			if ( $error !== null ) {
				return $error;
			}
			return ( new EntitySearch() )->execute( $schema, $query, $this->getAuthority() );
		} catch ( InvalidSubjectSummaryCursorException ) {
			return [ 'error' => 'invalid-cursor' ];
		} catch ( InvalidArgumentException | JsonException ) {
			return [ 'error' => 'invalid-query' ];
		} catch ( OverflowException ) {
			return [ 'error' => 'response-too-large' ];
		}
	}

	private function pageEntityPresence( string $requestedIds ): array {
		if ( strlen( $requestedIds ) > 1600 || !preg_match( '/\A[1-9][0-9]{0,14}(?:\|[1-9][0-9]{0,14}){0,99}\z/D', $requestedIds ) ) {
			$this->dieWithError( 'userai-invalid-id', 'userai-invalid-id' );
		}
		$subjects = SWSExtension::getInstance()->getSubjectRepository();
		$authority = $this->getAuthority();
		$states = [];
		foreach ( array_unique( explode( '|', $requestedIds ) ) as $id ) {
			$pageId = (int)$id;
			$title = Title::newFromID( $pageId );
			if ( $title === null || !$authority->authorizeRead( 'read', $title ) ) {
				$states[$pageId] = 'unverified';
				continue;
			}
			// Use the same published page data as page-subjects, including non-main Subjects.
			$pageSubjects = $subjects->getSubjectsByPageId( new PageId( $pageId ) );
			$states[$pageId] = $pageSubjects->getAllSubjects()->asArray() === [] ? 'without-entities' : 'with-entities';
		}
		return $states;
	}

	private function readSubject( string $id ): array {
		$sws = SWSExtension::getInstance();
		$parsed = strlen( $id ) <= 255 ? $sws->getSubjectIdParser( true )->parse( $id ) : null;
		if ( $parsed === null ) {
			$this->dieWithError( 'userai-invalid-id', 'userai-invalid-id' );
		}
		$presenter = new RestGetSubjectPresenter();
		$sws->newGetSubjectQuery( $presenter, $this->getAuthority() )->execute(
			subjectId: $parsed->text,
			includePageIdentifiers: true,
			includeReferencedSubjects: false
		);
		$data = $presenter->getJsonArray();
		if ( !isset( $data['subjects'][$parsed->text] ) ) {
			$this->dieWithError( 'userai-not-found', 'userai-not-found' );
		}
		// Use an opaque JSON field so Action API array metadata cannot alter SWS's REST shape.
		return [ 'version' => self::VERSION, 'data' => json_encode( $data, JSON_THROW_ON_ERROR ) ];
	}

	private function orderDraftReviewText( string $text, string $reason ): string {
		$intro = $this->msg( 'userai-order-review-draft-intro' )->inContentLanguage()->text();
		if ( $reason !== '' ) {
			$intro = $this->msg( 'userai-order-review-draft-changed' )->inContentLanguage()->text() .
				" " . $reason . "\n\n" .
				$this->msg( 'userai-order-review-draft-changed-intro' )->inContentLanguage()->text();
		}
		return $intro . "\n\n" . $text;
	}

	public function getAllowedParams(): array {
		return [
			'operation' => [ self::PARAM_TYPE => [ ...self::HANDSHAKE, ...self::REVIEW_OPERATIONS, 'next-order-number', 'clear-reviewed-report', 'save-progress', 'context', 'help', 'catalog', 'profile-template', ...self::INSPECTION_OPERATIONS, 'subject', 'page-subjects', 'page-entity-presence', 'classifications', ...self::SCHEMA_OPERATIONS ], self::PARAM_REQUIRED => true ],
			'reviewtext' => [ self::PARAM_TYPE => 'string' ],
			'reviewdraftreason' => [ self::PARAM_TYPE => 'string' ],
			'reviewphase' => [ self::PARAM_TYPE => OrderReviewStore::PHASES ],
			'reporttoken' => [ self::PARAM_TYPE => 'string' ],
			'task' => [ self::PARAM_TYPE => 'string' ],
			'summary' => [ self::PARAM_TYPE => 'string' ],
			'status' => [ self::PARAM_TYPE => [ 'running', 'paused', 'completed', 'decision', 'draft', 'fields', 'approved', 'stopped' ] ],
			'topic' => [ self::PARAM_TYPE => self::TOPICS, self::PARAM_DFLT => 'overview' ],
			'id' => [ self::PARAM_TYPE => 'string' ],
			'name' => [ self::PARAM_TYPE => 'string' ],
			'toolname' => [ self::PARAM_TYPE => 'string' ],
			'toolcatalog' => [ self::PARAM_TYPE => 'boolean' ],
			'toolargs' => [ self::PARAM_TYPE => 'string' ],
			'templatetitle' => [ self::PARAM_TYPE => 'string' ],
			'templatelanguage' => [ self::PARAM_TYPE => 'string' ],
			'classificationtitle' => [ self::PARAM_TYPE => 'string' ],
			'classificationvalue' => [ self::PARAM_TYPE => 'string' ],
			'classificationlimit' => [
				self::PARAM_TYPE => 'integer', self::PARAM_MIN => 1, self::PARAM_MAX => 100, self::PARAM_DFLT => 50,
			],
			'cursor' => [ self::PARAM_TYPE => 'string' ],
			'entityquery' => [ self::PARAM_TYPE => 'string' ],
			'entitypageids' => [ self::PARAM_TYPE => 'string' ],
			'pageid' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 1 ],
		];
	}

	public function isReadMode(): bool { return true; }

	public function isWriteMode(): bool {
		return in_array( $this->getRequest()->getVal( 'operation' ), [ 'order-tool', 'next-order-number', 'clear-reviewed-report', 'save-progress', 'order-review-create', 'order-review-stop' ], true );
	}
}
