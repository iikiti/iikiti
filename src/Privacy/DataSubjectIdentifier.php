<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

/**
 * Immutable identifier for a GDPR / privacy data subject.
 *
 * At least one of {@see $userId}, {@see $email}, or {@see $subjectId} must be provided.
 * `$siteId === 0` denotes a global/cross-site scope; `$siteId > 0` restricts operations
 * strictly to that site.
 */
final readonly class DataSubjectIdentifier
{
	public ?string $email;

	public function __construct(
		public ?int $userId = null,
		?string $email = null,
		public ?string $subjectId = null,
		public int $siteId = 0,
	) {
		$normalizedEmail = null !== $email && '' !== trim($email) ?
			mb_strtolower(trim($email)) :
			null;
		$this->email = $normalizedEmail;

		if (null === $this->userId && null === $this->email && (null === $this->subjectId || '' === trim($this->subjectId))) {
			throw new \InvalidArgumentException('DataSubjectIdentifier requires at least one of userId, email, or subjectId.');
		}
		if ($this->siteId < 0) {
			throw new \InvalidArgumentException('siteId must be >= 0 (0 = global).');
		}
	}

	public function hasUserId(): bool
	{
		return null !== $this->userId && $this->userId > 0;
	}

	public function hasEmail(): bool
	{
		return null !== $this->email && '' !== $this->email;
	}

	public function hasSubjectId(): bool
	{
		return null !== $this->subjectId && '' !== trim($this->subjectId);
	}

	public function isGlobal(): bool
	{
		return 0 === $this->siteId;
	}
}
