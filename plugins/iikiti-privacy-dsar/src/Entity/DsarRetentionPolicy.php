<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\PrivacyDsar\Repository\DsarRetentionPolicyRepository;

#[ORM\Entity(repositoryClass: DsarRetentionPolicyRepository::class)]
#[ORM\Table(name: 'dsar_retention_policies')]
class DsarRetentionPolicy
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId = 0;

	#[ORM\Column(name: 'contributor_key', type: Types::STRING, length: 120)]
	private string $contributorKey;

	#[ORM\Column(name: 'category_key', type: Types::STRING, length: 80)]
	private string $categoryKey;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = false;

	#[ORM\Column(name: 'retention_days', type: Types::INTEGER)]
	private int $retentionDays;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $action = 'delete';

	#[ORM\Column(name: 'legal_basis', type: Types::STRING, length: 64)]
	private string $legalBasis = 'legal_obligation';

	#[ORM\Column(name: 'updated_by_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $updatedByUserId = null;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $contributorKey,
		string $categoryKey,
		int $retentionDays,
		string $action = 'delete',
		string $legalBasis = 'legal_obligation',
	) {
		$this->siteId = $siteId;
		$this->contributorKey = $contributorKey;
		$this->categoryKey = $categoryKey;
		$this->retentionDays = $retentionDays;
		$this->action = $action;
		$this->legalBasis = $legalBasis;
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null !== $this->id ? (int) $this->id : null;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getContributorKey(): string
	{
		return $this->contributorKey;
	}

	public function getCategoryKey(): string
	{
		return $this->categoryKey;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->touch();

		return $this;
	}

	public function getRetentionDays(): int
	{
		return $this->retentionDays;
	}

	public function setRetentionDays(int $retentionDays): self
	{
		$this->retentionDays = $retentionDays;
		$this->touch();

		return $this;
	}

	public function getAction(): string
	{
		return $this->action;
	}

	public function setAction(string $action): self
	{
		$this->action = $action;
		$this->touch();

		return $this;
	}

	public function getLegalBasis(): string
	{
		return $this->legalBasis;
	}

	public function setLegalBasis(string $legalBasis): self
	{
		$this->legalBasis = $legalBasis;
		$this->touch();

		return $this;
	}

	public function setUpdatedByUserId(?int $userId): self
	{
		$this->updatedByUserId = $userId;
		$this->touch();

		return $this;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'contributorKey' => $this->contributorKey,
			'categoryKey' => $this->categoryKey,
			'enabled' => $this->enabled,
			'retentionDays' => $this->retentionDays,
			'action' => $this->action,
			'legalBasis' => $this->legalBasis,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
