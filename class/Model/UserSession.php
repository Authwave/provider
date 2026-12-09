<?php
namespace Authwave\Model;

use DateTimeImmutable;

readonly class UserSession {
	public function __construct(
		public string $id,
		public string $userId,
		public DateTimeImmutable $createdAt,
		public ?DateTimeImmutable $expiresAt,
		public ?DateTimeImmutable $endedAt = null,
		public ?DateTimeImmutable $lastActivityAt = null,
		public ?int $idleTimeoutMinutes = null,
		public bool $managed = false,
		public bool $clientEnforced = false,
	) {}
	public function isActive(DateTimeImmutable $now):bool {
		if($this->endedAt !== null || ($this->expiresAt !== null && $this->expiresAt <= $now)
		|| (!$this->managed && $this->expiresAt === null)) {
			return false;
		}

		return !$this->managed || $this->clientEnforced || $this->idleTimeoutMinutes === 0
			|| ($this->lastActivityAt !== null
			&& $this->idleTimeoutMinutes !== null && $this->idleTimeoutMinutes > 0
			&& $this->lastActivityAt->modify("+{$this->idleTimeoutMinutes} minutes") > $now);
	}
	/** Positive limits can shorten a live session; zero explicitly removes that limit. */
	public function withPolicy(ApplicationSessionPolicy $policy):self {
		if($this->clientEnforced) {
			return $this;
		}
		$expiry = $policy->maximumLifetimeMinutes === 0 ? null
			: $this->createdAt->modify("+{$policy->maximumLifetimeMinutes} minutes");
		if($expiry !== null && $this->expiresAt !== null) {
			$expiry = min($expiry, $this->expiresAt);
		}
		$idle = $policy->idleTimeoutMinutes;
		if($idle > 0 && ($this->idleTimeoutMinutes ?? 0) > 0) {
			$idle = min($idle, $this->idleTimeoutMinutes);
		}
		return new self($this->id, $this->userId, $this->createdAt, $expiry,
			$this->endedAt, $this->lastActivityAt, $idle, $this->managed, $this->clientEnforced);
	}

}
