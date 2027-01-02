<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

final class ToolUnavailable extends \RuntimeException {
	public function __construct() {
		parent::__construct( 'Required UAI tool is unavailable.' );
	}
}
