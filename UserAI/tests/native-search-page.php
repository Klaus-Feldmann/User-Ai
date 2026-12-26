<?php
declare( strict_types = 1 );

// Test the real NativeTools dispatch and exception conversion with a minimal
// simulation of the MediaWiki API contract. No production wiki writes or requests.
namespace MediaWiki\Context {
	interface IContextSource {}
	class DerivativeContext {
		public function __construct( IContextSource $ctx ) {}
		public function setAuthority( $authority ): void {}
		public function setRequest( $request ): void { $this->request = $request; }
		public mixed $request;
	}
}
namespace MediaWiki\Request {
	class DerivativeRequest {
		public function __construct( $parent, public array $params, bool $write ) {}
	}
}
namespace MediaWiki\Registration {
	class ExtensionRegistry {
		public static function getInstance(): self { return new self(); }
		public function isLoaded( string $name ): bool { return false; }
	}
}
namespace CirrusSearch { class CirrusSearch {} }
namespace MediaWiki {
	class MediaWikiServices {
		public static bool $cirrus = true;
		public static function getInstance(): self { return new self(); }
		public function getSearchEngineFactory(): self { return $this; }
		public function create(): object { return self::$cirrus ? new \CirrusSearch\CirrusSearch() : new \stdClass(); }
		public function getSearchEngineConfig(): self { return $this; }
		public function defaultNamespaces(): array { return [ 0, 4000 ]; }
	}
}
namespace MediaWiki\Api {
	class ApiUsageException extends \Exception {
		public function __construct( public string $nativeCode ) { parent::__construct( $nativeCode ); }
		public function getStatusValue(): string { return $this->nativeCode; }
	}
	class ApiMain {
		public static array $calls = [];
		public static ?string $titleError = 'search-title-disabled';
		public static ?string $textError = null;
		private array $response = [];
		private array $params;
		public function __construct( $ctx, bool $write, bool $internal ) { $this->params = $ctx->request->params; }
		public function execute(): void {
			self::$calls[] = $this->params;
			$error = ( $this->params['srwhat'] ?? '' ) === 'title' ? self::$titleError : self::$textError;
			if ( $error !== null ) { throw new ApiUsageException( $error ); }
			$this->response = [ 'query' => (object)[ 'search' => [ (object)[ 'title' => 'Wikipedia:Lua/Skriptfehler/core' ] ] ] ];
			if ( !isset( $this->params['sroffset'] ) ) { $this->response['continue'] = [ 'sroffset' => 1, 'continue' => '-||' ]; }
		}
		public function getResult(): self { return $this; }
		public function getResultData( $key, array $opts ): array { return $this->response; }
		public function getErrorFormatter(): self { return $this; }
		public function arrayFromStatus( string $code, string $type, string $format ): array {
			return $type === 'error' ? [ [ 'code' => $code, 'module' => 'query+search', 'text' => 'Native API diagnostic' ] ] : [];
		}
	}
}
namespace JsonSchema {
	class Validator {
		public function validate( object $args, object $schema ): void {}
		public function isValid(): bool { return true; }
	}
}
namespace AEWI\UserAI {
	class ToolCatalog {
		public static function read( bool $hasSws ): string {
			return json_encode( [ 'tools' => [ [ 'name' => 'search-page', 'inputSchema' => (object)[],
				'calls' => [ [ 'operation' => 'native-tool' ] ] ] ] ], JSON_THROW_ON_ERROR );
		}
	}
}
namespace {
	require_once __DIR__ . '/../src/NativeApiFailure.php';
	require_once __DIR__ . '/../src/SearchPageFallback.php';
	require_once __DIR__ . '/../src/NativeTools.php';
	use AEWI\UserAI\NativeApiFailure;
	use AEWI\UserAI\NativeTools;
	use MediaWiki\Api\ApiMain;
	use MediaWiki\MediaWikiServices;

	function check( bool $ok, string $message ): void {
		if ( !$ok ) { throw new RuntimeException( $message ); }
		echo "PASS $message\n";
	}
	$context = new class implements \MediaWiki\Context\IContextSource {
		public function getAuthority(): object { return new stdClass(); }
		public function getRequest(): object { return new stdClass(); }
	};
	$tools = new NativeTools( $context );
	$args = [ 'query' => 'Lua/Skriptfehler', 'mode' => 'title', 'namespaces' => [ 4000 ], 'limit' => 1 ];
	$r = $tools->invoke( 'search-page', (object)$args );
	check( count( ApiMain::$calls ) === 2 && ApiMain::$calls[0]['srwhat'] === 'title'
		&& ApiMain::$calls[1]['srwhat'] === 'text' && ApiMain::$calls[1]['srsearch'] === 'intitle:"Lua/Skriptfehler"'
		&& ApiMain::$calls[1]['srnamespace'] === '4000' && $r['data']->search[0]->title === 'Wikipedia:Lua/Skriptfehler/core',
		'actual NativeTools dispatch converts ApiUsageException into handled fallback' );
	ApiMain::$calls = [];
	$r = $tools->invoke( 'search-page', (object)( $args + [ 'continueFrom' => $r['nextCursor'] ] ) );
	check( count( ApiMain::$calls ) === 1 && ApiMain::$calls[0]['srwhat'] === 'text'
		&& ApiMain::$calls[0]['sroffset'] === '1' && $r['nextCursor'] === null,
		'actual native browse receives only original continuation on fallback' );
	ApiMain::$calls = [];
	MediaWikiServices::$cirrus = false;
	try { $tools->invoke( 'search-page', (object)$args ); throw new RuntimeException( 'unexpected fallback' ); }
	catch ( NativeApiFailure $e ) { check( count( ApiMain::$calls ) === 1 && $e->diagnostics[0]['code'] === 'search-title-disabled', 'other backend gets native diagnostic' ); }
	ApiMain::$calls = [];
	MediaWikiServices::$cirrus = true;
	ApiMain::$titleError = 'permissiondenied';
	try { $tools->invoke( 'search-page', (object)$args ); throw new RuntimeException( 'unexpected fallback' ); }
	catch ( NativeApiFailure $e ) { check( count( ApiMain::$calls ) === 1 && $e->diagnostics[0]['code'] === 'permissiondenied', 'non-title native failure is not masked' ); }
	ApiMain::$calls = [];
	ApiMain::$titleError = null;
	MediaWikiServices::$cirrus = false;
	$r = $tools->invoke( 'search-page', (object)$args );
	check( count( ApiMain::$calls ) === 1 && ApiMain::$calls[0]['srwhat'] === 'title', 'native title mode stays native when supported' );
}
