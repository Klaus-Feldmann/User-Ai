<?php
declare( strict_types = 1 );

namespace AEWI\UserAI;

final class OrderLimits {
	public const CONTENT = 500;
	public const MAINTENANCE = 5000;
	public const RESULT_PAGE = 100;

	public static function kind( array $plan ): string {
		if ( !$plan ) { return 'unplanned'; }
		return is_array( $plan[0] ?? null ) && ( $plan[0]['action'] ?? null ) === 'refresh-page-links' ? 'maintenance' : 'content';
	}

	public static function maximum( array $plan ): int {
		return self::kind( $plan ) === 'maintenance' ? self::MAINTENANCE : self::CONTENT;
	}

	/** The existing MEDIUMBLOB report is kept; large reports avoid pretty-print inflation. */
	public static function report( array $results ): string {
		if ( count( $results ) <= self::CONTENT ) {
			return json_encode( $results, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT );
		}
		// Compact but human-readable: one complete JSON object per line.
		return "[\n" . implode( ",\n", array_map( static fn ( $r ) =>
			json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ), $results ) ) . "\n]";
	}

	/** Preserve codes and explicit omission markers, not unbounded diagnostic text. */
	public static function boundedResult( array $result ): array {
		if ( isset( $result['mediaWikiDiagnostics'] ) ) {
			$original = $result['mediaWikiDiagnostics'];
			$bounded = [];
			$limited = count( $original ) > 3;
			foreach ( array_slice( $original, 0, 3 ) as $diagnostic ) {
				$entry = [];
				foreach ( $diagnostic as $key => $value ) {
					if ( is_string( $value ) ) {
						$entry[$key] = mb_strcut( $value, 0, 160, 'UTF-8' );
						$limited = $limited || $entry[$key] !== $value;
					}
				}
				$bounded[] = $entry;
			}
			$result['mediaWikiDiagnostics'] = $bounded;
			if ( $limited ) { $result['mediaWikiDiagnosticsLimited'] = true; }
		}
		return $result;
	}

	/** Preserve the old detailed response for small orders. Never truncate stored results. */
	public static function project( array $view, ?int $offset = null, ?int $limit = null ): array {
		if ( $offset === null && $limit === null && ( $view['planned'] ?? 0 ) <= self::CONTENT ) {
			return $view;
		}
		$results = $view['results'];
		$total = count( $results );
		$offset ??= 0;
		$limit ??= self::RESULT_PAGE;
		if ( $offset < 0 || $limit < 1 || $limit > self::RESULT_PAGE ) {
			throw new \InvalidArgumentException( 'Invalid result page bounds.' );
		}
		$confirmed = count( array_filter( $results, static fn ( $r ) => $r['status'] === 'confirmed' ) );
		$later = count( array_filter( $results, static fn ( $r ) => $r['status'] === 'observed-later' ) );
		$view['results'] = array_slice( $results, $offset, $limit );
		$view['resultsTotal'] = $total;
		$view['resultOffset'] = $offset;
		$view['nextResultOffset'] = $offset + $limit < $total ? $offset + $limit : null;
		$view['confirmedTotal'] = $confirmed;
		$view['observedLaterTotal'] = $later;
		$view['exceptionTotal'] = $total - $confirmed - $later;
		return $view;
	}
}
