<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use RuntimeException;

/** Only client-facing MediaWiki diagnostics, never the raw response or stack trace. */
final class NativeApiFailure extends RuntimeException {
	public function __construct( public readonly array $diagnostics ) {
		parent::__construct( 'MediaWiki returned an error or warning.' );
	}

	public static function message( string $type, array $entry ): array {
		$message = [ 'type' => $type ];
		foreach ( [ 'code', 'module' ] as $key ) {
			if ( is_string( $entry[$key] ?? null ) ) {
				$message[$key] = $entry[$key];
			}
		}
		foreach ( [ 'text', 'info', 'message', 'warning' ] as $key ) {
			if ( is_string( $entry[$key] ?? null ) ) {
				$message[$key] = $entry[$key];
			}
		}
		return $message;
	}
}
