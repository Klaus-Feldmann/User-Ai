<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

/** Never consume another plan item after a failed durability boundary. */
final class OrderCommitFailure extends \RuntimeException {
}
