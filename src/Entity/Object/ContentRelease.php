<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;

/**
 * Site-scoped Coordinated Content Release / Campaign bundle that groups
 * heterogeneous staged changes across DbObjects and plugin entities for
 * unified preview, single-gate approval, atomic publish, and grouped rollback.
 */
#[ORM\Entity(repositoryClass: ContentReleaseRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('contentrelease')]
class ContentRelease extends DbObject
{
	public const SITE_SPECIFIC = true;

	public const STATUS_DRAFT = 'draft';
	public const STATUS_IN_REVIEW = 'in_review';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_PUBLISHED = 'published';
	public const STATUS_ROLLED_BACK = 'rolled_back';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_ARCHIVED = 'archived';

	/** @var list<string> */
	public const VALID_STATUSES = [
		self::STATUS_DRAFT,
		self::STATUS_IN_REVIEW,
		self::STATUS_APPROVED,
		self::STATUS_SCHEDULED,
		self::STATUS_PUBLISHED,
		self::STATUS_ROLLED_BACK,
		self::STATUS_CANCELLED,
		self::STATUS_ARCHIVED,
	];

	/** @var list<string> */
	public const ACTIVE_STATUSES = [
		self::STATUS_DRAFT,
		self::STATUS_IN_REVIEW,
		self::STATUS_APPROVED,
		self::STATUS_SCHEDULED,
	];

	/** @var list<string> */
	public const LOCKED_FOR_EDIT_STATUSES = [
		self::STATUS_IN_REVIEW,
		self::STATUS_APPROVED,
		self::STATUS_SCHEDULED,
		self::STATUS_PUBLISHED,
		self::STATUS_ROLLED_BACK,
		self::STATUS_CANCELLED,
		self::STATUS_ARCHIVED,
	];

	#[ORM\Column(name: 'release_slug', type: Types::STRING, length: 128, nullable: true)]
	private ?string $releaseSlug = null;

	#[ORM\Column(name: 'release_status', type: Types::STRING, length: 32, nullable: true)]
	private ?string $releaseStatus = self::STATUS_DRAFT;

	#[ORM\Column(name: 'release_scheduled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $releaseScheduledAt = null;

	#[ORM\Column(name: 'release_published_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $releasePublishedAt = null;

	#[ORM\Column(name: 'release_rolled_back_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $releaseRolledBackAt = null;

	#[ORM\Column(name: 'release_workflow_instance_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $releaseWorkflowInstanceId = null;

	#[ORM\Column(name: 'release_rollback_available', type: Types::BOOLEAN, nullable: true)]
	private ?bool $releaseRollbackAvailable = false;

	public function getName(): string
	{
		$val = $this->getProperties()->get('name')?->getValue();

		return is_string($val) ? trim($val) : '';
	}

	public function setName(string $name): void
	{
		$this->setProperty('name', mb_substr(trim($name), 0, 191));
	}

	public function getDescription(): string
	{
		$val = $this->getProperties()->get('description')?->getValue();

		return is_string($val) ? trim($val) : '';
	}

	public function setDescription(string $description): void
	{
		$this->setProperty('description', trim($description));
	}

	/** @return list<string> */
	public function getTags(): array
	{
		$val = $this->getProperties()->get('tags')?->getValue();
		if (!is_array($val)) {
			return [];
		}

		$tags = [];
		foreach ($val as $tag) {
			if (is_string($tag) && '' !== trim($tag)) {
				$tags[] = mb_substr(trim($tag), 0, 64);
			}
		}

		return array_values(array_unique($tags));
	}

	/** @param list<string> $tags */
	public function setTags(array $tags): void
	{
		$clean = [];
		foreach ($tags as $tag) {
			$trimmed = mb_substr(trim($tag), 0, 64);
			if ('' !== $trimmed) {
				$clean[] = $trimmed;
			}
		}
		$this->setProperty('tags', array_values(array_unique($clean)));
	}

	public function getReleaseSlug(): ?string
	{
		return $this->releaseSlug;
	}

	public function setReleaseSlug(?string $releaseSlug): void
	{
		$this->releaseSlug = null !== $releaseSlug && '' !== trim($releaseSlug) ?
			mb_substr(strtolower(trim($releaseSlug)), 0, 128) :
			null;
	}

	public function getReleaseStatus(): string
	{
		return $this->releaseStatus ?? self::STATUS_DRAFT;
	}

	public function setReleaseStatus(string $status): void
	{
		if (!in_array($status, self::VALID_STATUSES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid release status "%s".', $status));
		}
		$this->releaseStatus = $status;
	}

	public function isEditable(): bool
	{
		return self::STATUS_DRAFT === $this->getReleaseStatus();
	}

	public function isPreviewable(): bool
	{
		return in_array($this->getReleaseStatus(), self::ACTIVE_STATUSES, true);
	}

	public function getReleaseScheduledAt(): ?\DateTimeImmutable
	{
		return $this->releaseScheduledAt;
	}

	public function setReleaseScheduledAt(?\DateTimeImmutable $scheduledAt): void
	{
		$this->releaseScheduledAt = $scheduledAt?->setTimezone(new \DateTimeZone('UTC'));
	}

	public function getReleasePublishedAt(): ?\DateTimeImmutable
	{
		return $this->releasePublishedAt;
	}

	public function setReleasePublishedAt(?\DateTimeImmutable $publishedAt): void
	{
		$this->releasePublishedAt = $publishedAt?->setTimezone(new \DateTimeZone('UTC'));
	}

	public function getReleaseRolledBackAt(): ?\DateTimeImmutable
	{
		return $this->releaseRolledBackAt;
	}

	public function setReleaseRolledBackAt(?\DateTimeImmutable $rolledBackAt): void
	{
		$this->releaseRolledBackAt = $rolledBackAt?->setTimezone(new \DateTimeZone('UTC'));
	}

	public function getReleaseWorkflowInstanceId(): ?int
	{
		return null !== $this->releaseWorkflowInstanceId ? (int) $this->releaseWorkflowInstanceId : null;
	}

	public function setReleaseWorkflowInstanceId(int|string|null $instanceId): void
	{
		$this->releaseWorkflowInstanceId = $instanceId;
	}

	public function isRollbackAvailable(): bool
	{
		return true === $this->releaseRollbackAvailable;
	}

	public function setRollbackAvailable(bool $available): void
	{
		$this->releaseRollbackAvailable = $available;
	}
}
