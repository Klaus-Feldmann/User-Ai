<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

/** Mandatory transport stop policy, independent of profile or research configuration. */
final class AccessPolicy {
	public const STOP_VERSION = 1;

	public static function stopPolicy(): array {
		return [
			'version' => self::STOP_VERSION,
			'stopOn' => [ 'connection', 'approval', 'required-tool', 'technical-failure' ],
			'fallbackAllowed' => false,
			'userResponseRequired' => true,
			'verifyBeforeResume' => true,
			'automaticReplayAllowed' => false,
		];
	}

	public static function stop( string $reason ): array {
		return [ 'uaiStop' => [ 'required' => true, 'reason' => $reason ] + self::stopPolicy() ];
	}

	public static function forExternalResearch( bool $allowed ): string {
		return 'Access this wiki exclusively through UAI. If UAI access, approval or a required tool is unavailable or fails technically, STOP the affected task; report the evidence and wait for the user to respond. Do not substitute any other access path or source, speculate about the missing result, or replay an uncertain write. Verify recovery before continuing. This rule takes precedence over every profile and research setting. ' .
			( $allowed
				? 'For separate, authorized external research tasks, public external sources are permitted without a separate approval for every source; distinguish and cite external findings. Never use them as a substitute for a failed UAI step. Respect narrower user instructions. Do not send private wiki content or credentials to external services without authorization. '
				: 'External Internet research is disabled for this wiki work by the administrator. Do not use client-side external research tools for the task; report when a necessary external source cannot be checked. ' ) .
			'UAI cannot technically enable or disable independent client tools.';
	}
}
