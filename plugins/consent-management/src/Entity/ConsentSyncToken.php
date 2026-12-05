<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'consent_sync_tokens')]
#[ORM\UniqueConstraint(name: 'uniq_consent_sync_tokens_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_consent_sync_tokens_expires_at', columns: ['expires_at'])]
class ConsentSyncToken
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64)]
	private string $tokenHash;

	#[ORM\Column(name: 'consent_group_id', type: Types::BIGINT)]
	private int $consentGroupId;

	#[ORM\Column(name: 'subject_id', type: Types::STRING, length: 128)]
	private string $subjectId;

	#[ORM\Column(name: 'source_site_id', type: Types::BIGINT)]
	private int $sourceSiteId;

	#[ORM\Column(name: 'target_site_id', type: Types::BIGINT)]
	private int $targetSiteId;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'consumed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $consumedAt = null;

	public function __construct(
		string $tokenHash,
		int $consentGroupId,
		string $subjectId,
		int $sourceSiteId,
		int $targetSiteId,
		int $ttlSeconds = 60,
	) {
		$this->tokenHash = $tokenHash;
		$this->consentGroupId = $consentGroupId;
		$this->subjectId = $subjectId;
		$this->sourceSiteId = $sourceSiteId;
		$this->targetSiteId = $targetSiteId;
		$this->expiresAt = (new \DateTimeImmutable())->modify(sprintf('+%d seconds', max(10, $ttlSeconds)));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getTokenHash(): string
	{
		return $this->tokenHash;
	}

	public function getConsentGroupId(): int
	{
		return $this->consentGroupId;
	}

	public function getSubjectId(): string
	{
		return $this->subjectId;
	}

	public function getSourceSiteId(): int
	{
		return $this->sourceSiteId;
	}

	public function getTargetSiteId(): int
	{
		return $this->targetSiteId;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getConsumedAt(): ?\DateTimeImmutable
	{
		return $this->consumedAt;
	}

	public function isUsable(?\DateTimeImmutable $now = null): bool
	{
		$ref = $now ?? new \DateTimeImmutable();

		return null === $this->consumedAt && $this->expiresAt > $ref;
	}

	public function markConsumed(): void
	{
		$this->consumedAt = new \DateTimeImmutable();
	}
}
