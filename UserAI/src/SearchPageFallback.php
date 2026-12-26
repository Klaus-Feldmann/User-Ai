<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use InvalidArgumentException;

/** Preserve title-search semantics across backends and across continuation pages. */
final class SearchPageFallback {
	private const STRATEGY = 'uaiSearchMode';
	private const NATIVE = 'native-title';
	private const CIRRUS = 'cirrus-intitle';

	public static function run( array $params, array $args, callable $browse, callable $isCirrus ): array {
		if ( ( $args['mode'] ?? '' ) !== 'title' ) {
			return $browse( $params, $args );
		}
		$strategy = self::NATIVE;
		$continued = isset( $args['continueFrom'] );
		if ( $continued ) {
			$cursor = json_decode( $args['continueFrom'], true, 8, JSON_THROW_ON_ERROR );
			if ( is_array( $cursor ) && array_key_exists( self::STRATEGY, $cursor ) ) {
				$strategy = $cursor[self::STRATEGY];
				if ( !in_array( $strategy, [ self::NATIVE, self::CIRRUS ], true ) ) {
					throw new InvalidArgumentException( 'Invalid title search continuation strategy.' );
				}
				unset( $cursor[self::STRATEGY] );
				$args['continueFrom'] = json_encode( $cursor, JSON_THROW_ON_ERROR );
			}
			// A legacy, untagged title cursor came from the native title mode.
		}
		if ( $strategy === self::CIRRUS ) {
			if ( !$isCirrus() ) {
				throw new InvalidArgumentException( 'Search backend changed. Restart the title search.' );
			}
			return self::tag( $browse( self::cirrusParams( $params, $args ), $args ), $strategy );
		}
		try {
			return self::tag( $browse( $params, $args ), $strategy );
		} catch ( NativeApiFailure $e ) {
			if ( $continued || !self::titleDisabled( $e ) || !$isCirrus() ) {
				throw $e;
			}
			return self::tag( $browse( self::cirrusParams( $params, $args ), $args ), self::CIRRUS );
		}
	}

	private static function titleDisabled( NativeApiFailure $e ): bool {
		// Only the documented native error may trigger a different query; do not mask
		// permission errors, bad requests, warnings or backend failures.
		if ( $e->diagnostics === [] ) {
			return false;
		}
		foreach ( $e->diagnostics as $d ) {
			if ( ( $d['type'] ?? null ) !== 'error' || ( $d['code'] ?? null ) !== 'search-title-disabled' ) {
				return false;
			}
		}
		return true;
	}

	private static function cirrusParams( array $params, array $args ): array {
		$params['srsearch'] = 'intitle:"' . addcslashes( $args['query'], '\\"' ) . '"';
		$params['srwhat'] = 'text';
		return $params;
	}

	private static function tag( array $result, string $strategy ): array {
		if ( isset( $result['nextCursor'] ) ) {
			$cursor = json_decode( $result['nextCursor'], true, 8, JSON_THROW_ON_ERROR );
			$cursor[self::STRATEGY] = $strategy;
			$result['nextCursor'] = json_encode( $cursor, JSON_THROW_ON_ERROR );
		}
		return $result;
	}
}
