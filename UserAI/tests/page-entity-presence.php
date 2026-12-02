<?php

declare( strict_types = 1 );

namespace {
	class ApiBase {
		public function getAuthority(): object {
			return new class {
				public function authorizeRead( string $action, object $title ): bool {
					return $action === 'read' && $title->id !== 4;
				}
			};
		}

		public function dieWithError( string $message, string $code ): never {
			throw new \InvalidArgumentException( $code );
		}
	}
}

namespace MediaWiki\Title {
	class Title {
		private function __construct( public int $id ) {}

		public static function newFromID( int $id ): ?self {
			return $id === 5 ? null : new self( $id );
		}
	}
}

namespace AEWI\SWS\Domain\Page {
	class PageId {
		public function __construct( public int $id ) {}
	}
}

namespace AEWI\SWS {
	use AEWI\SWS\Domain\Page\PageId;

	class SWSExtension {
		public static array $lookedUp = [];

		public static function getInstance(): self {
			return new self();
		}

		public function getSubjectRepository(): self {
			return $this;
		}

		public function getSubjectsByPageId( PageId $page ): object {
			self::$lookedUp[] = $page->id;
			return new class ( $page->id ) {
				public function __construct( private int $id ) {}

				public function getAllSubjects(): self {
					return $this;
				}

				public function asArray(): array {
					return match ( $this->id ) {
						1 => [ 'main' => [ 'schema' => 'S11' ] ],
						2 => [ 'secondary' => [ 'schema' => 'S19' ] ],
						default => [],
					};
				}
			};
		}
	}
}

namespace {
	use AEWI\SWS\SWSExtension;
	use AEWI\UserAI\ApiUserAI;

	require dirname( __DIR__ ) . '/src/ApiUserAI.php';

	$scan = new ReflectionMethod( ApiUserAI::class, 'pageEntityPresence' );
	$expected = [
		1 => 'with-entities',
		2 => 'with-entities',
		3 => 'without-entities',
		4 => 'unverified',
		5 => 'unverified',
	];
	if ( $scan->invoke( new ApiUserAI(), '1|2|3|4|5|2' ) !== $expected ||
		SWSExtension::$lookedUp !== [ 1, 2, 3 ]
	) {
		throw new RuntimeException( 'Unexpected entity classification or unreadable page lookup.' );
	}
	foreach ( [ '', '0', '42|invalid', implode( '|', range( 1, 101 ) ) ] as $input ) {
		try {
			$scan->invoke( new ApiUserAI(), $input );
			throw new RuntimeException( 'Invalid page IDs were accepted.' );
		} catch ( InvalidArgumentException $e ) {
			if ( $e->getMessage() !== 'userai-invalid-id' ) {
				throw $e;
			}
		}
	}
	echo "Page entity presence checks passed.\n";
}
