<?php
declare( strict_types = 1 );

namespace AEWI\UserAI;

/** Fixed client-safe diagnostics for the read-only RPL integration. */
final class RplStatusFailure extends \RuntimeException {
	public function __construct( public readonly string $reason, string $message ) {
		parent::__construct( $message );
	}
}
