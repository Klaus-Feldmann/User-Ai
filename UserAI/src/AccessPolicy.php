<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

/** Describes wiki access and client-side research separately; grants no permissions. */
final class AccessPolicy {
	public static function forExternalResearch( bool $allowed ): string {
		return 'Access this wiki exclusively through UAI. Other access paths to this wiki require separate, explicit supervisor approval for the specific access. ' .
			( $allowed
				? 'Relevant research in public external sources using the client’s own available tools is permitted without a separate approval for every source; distinguish and cite external findings. Respect the user’s narrower instructions. Do not send private wiki content or credentials to external services without authorization. '
				: 'External Internet research is disabled for this wiki work by the administrator. Do not use client-side external research tools for the task; report when a necessary external source cannot be checked. ' ) .
			'UAI cannot technically enable or disable independent client tools. Stop the task and report the tool, affected step and observed failure if a required UAI tool is missing or fails technically.';
	}
}
