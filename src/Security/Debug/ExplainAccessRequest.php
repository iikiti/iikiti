<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Debug;

/**
 * Immutable input DTO for the read-only Explain Access simulator.
 */
final readonly class ExplainAccessRequest
{
	public const string AUTH_AUTHENTICATED = 'authenticated';
	public const string AUTH_MFA_PENDING = 'mfa_pending';
	public const string AUTH_RECENT_SUDO = 'recent_sudo';
	public const string AUTH_STALE_SUDO = 'stale_sudo';
	public const string AUTH_ANONYMOUS = 'anonymous';

	/** @var list<string> */
	public const array VALID_AUTH_STATES = [
		self::AUTH_AUTHENTICATED,
		self::AUTH_MFA_PENDING,
		self::AUTH_RECENT_SUDO,
		self::AUTH_STALE_SUDO,
		self::AUTH_ANONYMOUS,
	];

	public function __construct(
		public ?int $userId,
		public int $siteId,
		public string $objectType,
		public string $action,
		public ?int $objectId = null,
		public ?string $voterAttribute = null,
		public string $simulatedAuthState = self::AUTH_AUTHENTICATED,
	) {
		if (!\in_array($this->simulatedAuthState, self::VALID_AUTH_STATES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid simulatedAuthState "%s".', $this->simulatedAuthState));
		}
		if ('' === trim($this->objectType)) {
			throw new \InvalidArgumentException('objectType must be a non-empty string.');
		}
		if ('' === trim($this->action)) {
			throw new \InvalidArgumentException('action must be a non-empty string.');
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$userIdRaw = $data['userId'] ?? null;
		$userId = null !== $userIdRaw && '' !== $userIdRaw ? (int) $userIdRaw : null;
		if (null !== $userId && $userId <= 0) {
			$userId = null;
		}

		$objectIdRaw = $data['objectId'] ?? null;
		$objectId = null !== $objectIdRaw && '' !== $objectIdRaw ? (int) $objectIdRaw : null;
		if (null !== $objectId && $objectId <= 0) {
			$objectId = null;
		}

		$voterAttr = isset($data['voterAttribute']) && \is_string($data['voterAttribute']) ? trim($data['voterAttribute']) : null;
		if ('' === $voterAttr) {
			$voterAttr = null;
		}

		$authState = isset($data['simulatedAuthState']) && \is_string($data['simulatedAuthState']) ?
			trim($data['simulatedAuthState']) :
			(null === $userId ? self::AUTH_ANONYMOUS : self::AUTH_AUTHENTICATED);

		return new self(
			userId: $userId,
			siteId: max(0, (int) ($data['siteId'] ?? 0)),
			objectType: trim((string) ($data['objectType'] ?? 'Page')),
			action: strtolower(trim((string) ($data['action'] ?? 'read'))),
			objectId: $objectId,
			voterAttribute: $voterAttr,
			simulatedAuthState: $authState,
		);
	}
}
