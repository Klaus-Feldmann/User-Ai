<?php
declare( strict_types = 1 );

require_once __DIR__ . '/../src/NativeApiFailure.php';
require_once __DIR__ . '/../src/SearchPageFallback.php';

use AEWI\UserAI\NativeApiFailure;
use AEWI\UserAI\SearchPageFallback;

function check( bool $ok, string $message ): void {
	if ( !$ok ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}

function fail( string $code ): NativeApiFailure {
	return new NativeApiFailure( [ [ 'type' => 'error', 'code' => $code,
		'info' => $code === 'search-title-disabled' ? '"title" search is disabled.' : 'error' ] ] );
}

$a = [ 'query' => 'Lua/Skriptfehler', 'mode' => 'title', 'namespaces' => [ 4000 ], 'limit' => 1 ];
$p = [ 'list' => 'search', 'srsearch' => $a['query'], 'srwhat' => 'title', 'srnamespace' => '4000',
	'srlimit' => 1, 'srprop' => 'snippet' ];
$next = json_encode( [ 'sroffset' => 1, 'continue' => '-||' ], JSON_THROW_ON_ERROR );
$result = [ 'data' => [ 'search' => [ [ 'title' => 'Wikipedia:Lua/Skriptfehler' ] ] ], 'nextCursor' => $next ];
$calls = [];
$native = static function ( array $params, array $args ) use ( &$calls, $result ): array {
	$calls[] = [ $params, $args ];
	return $result;
};
$cirrus = static fn (): bool => true;
$other = static fn (): bool => false;

$r = SearchPageFallback::run( $p, $a, $native, $other );
check( $calls === [ [ $p, $a ] ] && $r['data'] === $result['data'], 'native title success unchanged' );
$cursor = json_decode( $r['nextCursor'], true, 8, JSON_THROW_ON_ERROR );
check( $cursor['uaiSearchMode'] === 'native-title', 'native continuation strategy recorded' );
$nativeCursor = $r['nextCursor'];

$calls = [];
$textArgs = [ 'query' => 'Lua/Skriptfehler', 'mode' => 'text' ];
$textParams = array_replace( $p, [ 'srwhat' => 'text' ] );
check( SearchPageFallback::run( $textParams, $textArgs, $native, $cirrus ) === $result
	&& $calls === [ [ $textParams, $textArgs ] ], 'text mode and cursor unchanged' );

$calls = [];
$disabled = static function ( array $params, array $args ) use ( &$calls, $result ): array {
	$calls[] = [ $params, $args ];
	if ( $params['srwhat'] === 'title' ) { throw fail( 'search-title-disabled' ); }
	return $result;
};
$r = SearchPageFallback::run( $p, $a, $disabled, $cirrus );
$expected = array_replace( $p, [ 'srwhat' => 'text', 'srsearch' => 'intitle:"Lua/Skriptfehler"' ] );
check( $calls === [ [ $p, $a ], [ $expected, $a ] ], 'confirmed native code triggers Cirrus fallback; namespace, limit and snippet retained' );
$fallbackCursor = $r['nextCursor'];
check( json_decode( $fallbackCursor, true, 8, JSON_THROW_ON_ERROR )['uaiSearchMode'] === 'cirrus-intitle', 'Cirrus continuation strategy recorded' );

$calls = [];
SearchPageFallback::run( $p, $a + [ 'continueFrom' => $fallbackCursor ], $disabled, $cirrus );
check( $calls === [ [ $expected, $a + [ 'continueFrom' => $next ] ] ], 'fallback continuation uses same strategy and native cursor without retry' );

$calls = [];
SearchPageFallback::run( $p, $a + [ 'continueFrom' => $nativeCursor ], $native, $other );
check( $calls === [ [ $p, $a + [ 'continueFrom' => $next ] ] ], 'native continuation does not switch query' );

$calls = [];
try { SearchPageFallback::run( $p, $a + [ 'continueFrom' => $nativeCursor ], $disabled, $cirrus ); throw new RuntimeException( 'unexpected fallback' ); }
catch ( NativeApiFailure $e ) { check( count( $calls ) === 1 && $e->diagnostics[0]['code'] === 'search-title-disabled', 'native continuation refuses a strategy switch' ); }

$calls = [];
try { SearchPageFallback::run( $p, $a + [ 'continueFrom' => $next ], $disabled, $cirrus ); throw new RuntimeException( 'unexpected fallback' ); }
catch ( NativeApiFailure $e ) { check( count( $calls ) === 1, 'legacy continuation remains native' ); }

$calls = [];
try { SearchPageFallback::run( $p, $a + [ 'continueFrom' => $fallbackCursor ], $disabled, $other ); throw new RuntimeException( 'unexpected query' ); }
catch ( InvalidArgumentException $e ) { check( $calls === [], 'fallback cursor refuses changed backend' ); }

$calls = [];
try { SearchPageFallback::run( $p, $a, $disabled, $other ); throw new RuntimeException( 'unexpected fallback' ); }
catch ( NativeApiFailure $e ) { check( count( $calls ) === 1 && $e->diagnostics[0]['code'] === 'search-title-disabled', 'unsupported non-Cirrus backend reports native error' ); }

foreach ( [ fail( 'permissiondenied' ), fail( 'internal_api_error' ),
	new NativeApiFailure( [] ),
	new NativeApiFailure( [ [ 'type' => 'warning', 'code' => 'search-title-disabled' ] ] ),
	new NativeApiFailure( [ [ 'type' => 'error', 'code' => 'search-title-disabled' ], [ 'type' => 'error', 'code' => 'permissiondenied' ] ] ) ] as $failure ) {
	$count = 0;
	$throws = static function () use ( &$count, $failure ): never { $count++; throw $failure; };
	try { SearchPageFallback::run( $p, $a, $throws, $cirrus ); throw new RuntimeException( 'unexpected fallback' ); }
	catch ( NativeApiFailure $e ) { check( $e === $failure && $count === 1, 'unrelated, mixed, empty or warning diagnostics preserved' ); }
}

$count = 0;
$failedFallback = static function () use ( &$count ): never {
	$count++;
	throw fail( $count === 1 ? 'search-title-disabled' : 'internal_api_error' );
};
try { SearchPageFallback::run( $p, $a, $failedFallback, $cirrus ); throw new RuntimeException( 'unexpected success' ); }
catch ( NativeApiFailure $e ) { check( $count === 2 && $e->diagnostics[0]['code'] === 'internal_api_error', 'failed fallback reports its native error without further retries' ); }

$calls = [];
$special = array_replace( $a, [ 'query' => 'A" OR B\\C' ] );
SearchPageFallback::run( array_replace( $p, [ 'srsearch' => $special['query'] ] ), $special, $disabled, $cirrus );
check( $calls[1][0]['srsearch'] === 'intitle:"A\\" OR B\\\\C"', 'quotes and backslashes escaped inside title phrase' );

$calls = [];
$badCursor = json_encode( [ 'sroffset' => 1, 'continue' => '-||', 'uaiSearchMode' => 'arbitrary' ], JSON_THROW_ON_ERROR );
try { SearchPageFallback::run( $p, $a + [ 'continueFrom' => $badCursor ], $native, $cirrus ); throw new RuntimeException( 'unexpected query' ); }
catch ( InvalidArgumentException $e ) { check( $calls === [], 'invalid continuation strategy rejected' ); }
