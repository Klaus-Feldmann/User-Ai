<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\Parser\ParserOutput;

/** Normalize only documented native numeric measurements; absent values are never inferred. */
final class ParserProfile {
	private const METRICS = [
		'cpuTime' => [ 'limitreport-cputime', 'seconds', false ],
		'wallTime' => [ 'limitreport-walltime', 'seconds', false ],
		'preprocessorNodes' => [ 'limitreport-ppvisitednodes', 'nodes', true ],
		'revisionSize' => [ 'limitreport-revisionsize', 'bytes', true ],
		'postExpandIncludeSize' => [ 'limitreport-postexpandincludesize', 'bytes', true ],
		'templateArgumentSize' => [ 'limitreport-templateargumentsize', 'bytes', true ],
		'expansionDepth' => [ 'limitreport-expansiondepth', 'levels', true ],
		'expensiveFunctionCount' => [ 'limitreport-expensivefunctioncount', 'calls', true ],
		'unstripDepth' => [ 'limitreport-unstrip-depth', 'levels', true ],
		'unstripSize' => [ 'limitreport-unstrip-size', 'bytes', true ],
		'luaTime' => [ 'scribunto-limitreport-timeusage', 'seconds', true ],
		'luaPeakMemory' => [ 'scribunto-limitreport-memusage', 'bytes', true ],
		'luaVirtualMemory' => [ 'scribunto-limitreport-virtmemusage', 'bytes', true ],
		'luaEstimatedMemory' => [ 'scribunto-limitreport-estmemusage', 'bytes', false ],
	];

	private static function number( mixed $value ): int|float|null {
		if ( !is_numeric( $value ) || !is_finite( (float)$value ) || $value < 0 ) { return null; }
		return $value + 0;
	}

	public static function read( ParserOutput $output ): array {
		$native = $output->getLimitReportData();
		$result = self::normalize( $native );
		// ParserOutput additionally exposes native clocks even when a parser omits the limit report.
		foreach ( [ 'cpuTime' => 'cpu', 'wallTime' => 'wall' ] as $key => $clock ) {
			if ( $result['metrics'][$key]['used'] === null ) {
				$value = self::number( $output->getTimeProfile( $clock ) );
				if ( $value !== null ) {
					$result['metrics'][$key]['used'] = $value;
					$result['metrics'][$key]['source'] = 'parser-output-time-profile';
					$result['metrics'][$key]['status'] = 'available';
				}
			}
		}
		$result['missingMetrics'] = array_keys( array_filter( $result['metrics'],
			static fn ( $metric ) => $metric['used'] === null ) );
		return $result;
	}

	public static function normalize( array $native ): array {
		$metrics = [];
		foreach ( self::METRICS as $key => [ $nativeKey, $unit, $paired ] ) {
			$raw = $native[$nativeKey] ?? null;
			$used = self::number( $paired && is_array( $raw ) ? ( $raw[0] ?? null ) : ( $paired ? null : $raw ) );
			$limit = $paired && is_array( $raw ) ? self::number( $raw[1] ?? null ) : null;
			$metrics[$key] = [
				'nativeKey' => $nativeKey, 'source' => 'native-limit-report', 'unit' => $unit,
				'used' => $used, 'limit' => $limit,
				'utilizationPercent' => $used !== null && $limit !== null && $limit > 0 ? round( 100 * $used / $limit, 3 ) : null,
				'status' => $used === null ? 'unavailable' : ( $paired && $limit === null ? 'limit-unavailable' : 'available' ),
			];
		}
		// Native legacy top-10 function timing report, not an exhaustive or exclusive cost attribution.
		$raw = $native['limitreport-timingprofile'] ?? null;
		$lines = [];
		$truncated = false;
		if ( is_array( $raw ) ) {
			foreach ( $raw as $line ) {
				if ( count( $lines ) >= 10 || !is_string( $line ) || strlen( $line ) > 1024 ) {
					$truncated = true;
					continue;
				}
				$lines[] = $line;
			}
		}
		return [
			'metrics' => $metrics,
			'missingMetrics' => array_keys( array_filter( $metrics, static fn ( $m ) => $m['used'] === null ) ),
			'functionTimingProfile' => [
				'status' => !is_array( $raw ) ? 'unavailable' : ( $truncated ? 'truncated' : 'available' ),
				'format' => 'native-top-functions: percent, milliseconds, calls, name (HTML-escaped)',
				'lines' => $lines, 'truncated' => $truncated,
			],
		];
	}
}
