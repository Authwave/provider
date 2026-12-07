<?php
namespace Authwave\Model;

use InvalidArgumentException;

readonly class ApplicationSessionPolicy {
	public function __construct(
		public string $applicationId,
		public int $maximumLifetimeMinutes = 0,
		public int $idleTimeoutMinutes = 0,
	) {
		if($maximumLifetimeMinutes < 0 || $maximumLifetimeMinutes > 65535
		|| $idleTimeoutMinutes < 0 || $idleTimeoutMinutes > 65535) {
			throw new InvalidArgumentException(
				"Choose timeouts between 0 and 65535 minutes; 0 disables a limit.");
		}
	}

	public function hasLimits():bool {
		return $this->maximumLifetimeMinutes > 0 || $this->idleTimeoutMinutes > 0;
	}
}
