<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Impersonation;

/**
 * Immutable context describing an active read-only "View As User" impersonation
 * session attached to the current request.
 */
final readonly class ImpersonationContext
{
	public function __construct(
		public int $sessionId,
		public int $actorUserId,
		public string $actorUsername,
		public int $targetUserId,
		public string $targetUsername,
		public \DateTimeImmutable $expiresAt,
		public string $reason,
		public int $siteId = 0,
		public bool $readOnly = true,
	) {
	}

	/**
	 * @return array{
	 *     active: true,
	 *     sessionId: int,
	 *     actorUserId: int,
	 *     actorUsername: string,
	 *     targetUserId: int,
	 *     targetUsername: string,
	 *     expiresAt: string,
	 *     reason: string,
	 *     siteId: int,
	 *     readOnly: bool
	 * }
	 */
	public function toArray(): array
	{
		return [
			'active' => true,
			'sessionId' => $this->sessionId,
			'actorUserId' => $this->actorUserId,
			'actorUsername' => $this->actorUsername,
			'targetUserId' => $this->targetUserId,
			'targetUsername' => $this->targetUsername,
			'expiresAt' => $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
			'reason' => $this->reason,
			'siteId' => $this->siteId,
			'readOnly' => $this->readOnly,
		];
	}
}
