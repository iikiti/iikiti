<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\TranslationJobRepository;

/**
 * Site-scoped translation job request for a content object (Page, CustomContentEntry, etc.).
 * Core persists job metadata and dispatches a Messenger notification; external/AI
 * translation plugins implement {@see \iikiti\CMS\Content\Translation\TranslationJobProviderInterface}.
 */
#[ORM\Entity(repositoryClass: TranslationJobRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('translationjob')]
class TranslationJob extends DbObject
{
	public const SITE_SPECIFIC = true;

	public const STATUS_PENDING = 'pending';
	public const STATUS_IN_PROGRESS = 'in_progress';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_FAILED = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	/** @var list<string> */
	public const VALID_STATUSES = [
		self::STATUS_PENDING,
		self::STATUS_IN_PROGRESS,
		self::STATUS_COMPLETED,
		self::STATUS_FAILED,
		self::STATUS_CANCELLED,
	];

	/** @var list<string> */
	public const OPEN_STATUSES = [
		self::STATUS_PENDING,
		self::STATUS_IN_PROGRESS,
	];

	#[ORM\Column(name: 'translation_job_source_object_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $sourceObjectId = null;

	#[ORM\Column(name: 'translation_job_source_object_type', type: Types::STRING, length: 64, nullable: true)]
	private ?string $sourceObjectType = null;

	#[ORM\Column(name: 'translation_job_source_locale', type: Types::STRING, length: 35, nullable: true)]
	private ?string $sourceLocale = null;

	#[ORM\Column(name: 'translation_job_target_locale', type: Types::STRING, length: 35, nullable: true)]
	private ?string $targetLocale = null;

	#[ORM\Column(name: 'translation_job_status', type: Types::STRING, length: 32, nullable: true)]
	private ?string $status = self::STATUS_PENDING;

	#[ORM\Column(name: 'translation_job_provider_key', type: Types::STRING, length: 64, nullable: true)]
	private ?string $providerKey = null;

	#[ORM\Column(name: 'translation_job_requested_by_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $requestedById = null;

	#[ORM\Column(name: 'translation_job_error', type: Types::TEXT, nullable: true)]
	private ?string $error = null;

	#[ORM\Column(name: 'translation_job_completed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $completedAt = null;

	public function __construct()
	{
		$this->setProperties(new ArrayCollection());
		$this->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
	}

	public function getSourceObjectId(): ?int
	{
		return null !== $this->sourceObjectId ? (int) $this->sourceObjectId : null;
	}

	public function setSourceObjectId(?int $sourceObjectId): void
	{
		$this->sourceObjectId = $sourceObjectId;
	}

	public function getSourceObjectType(): ?string
	{
		return $this->sourceObjectType;
	}

	public function setSourceObjectType(?string $sourceObjectType): void
	{
		$this->sourceObjectType = $sourceObjectType;
	}

	public function getSourceLocale(): ?string
	{
		return $this->sourceLocale;
	}

	public function setSourceLocale(?string $sourceLocale): void
	{
		$this->sourceLocale = $sourceLocale;
	}

	public function getTargetLocale(): ?string
	{
		return $this->targetLocale;
	}

	public function setTargetLocale(?string $targetLocale): void
	{
		$this->targetLocale = $targetLocale;
	}

	public function getStatus(): string
	{
		return $this->status ?? self::STATUS_PENDING;
	}

	public function setStatus(string $status): void
	{
		if (!in_array($status, self::VALID_STATUSES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid translation job status "%s".', $status));
		}
		$this->status = $status;
	}

	public function isOpen(): bool
	{
		return in_array($this->getStatus(), self::OPEN_STATUSES, true);
	}

	public function getProviderKey(): ?string
	{
		return $this->providerKey;
	}

	public function setProviderKey(?string $providerKey): void
	{
		$this->providerKey = $providerKey;
	}

	public function getRequestedById(): ?int
	{
		return null !== $this->requestedById ? (int) $this->requestedById : null;
	}

	public function setRequestedById(?int $requestedById): void
	{
		$this->requestedById = $requestedById;
	}

	public function getError(): ?string
	{
		return $this->error;
	}

	public function setError(?string $error): void
	{
		$this->error = $error;
	}

	public function getCompletedAt(): ?\DateTimeImmutable
	{
		return $this->completedAt;
	}

	public function setCompletedAt(?\DateTimeImmutable $completedAt): void
	{
		$this->completedAt = $completedAt;
	}
}
