<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_review_policies')]
#[ORM\Index(name: 'idx_ch_review_policies_site_enabled', columns: ['site_id', 'enabled', 'content_type', 'priority', 'id'])]
class ContentHealthReviewPolicy
{
	public const ASSIGNEE_ROLE = 'role';
	public const ASSIGNEE_USER = 'user';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'content_type', type: Types::STRING, length: 64)]
	private string $contentType = '*';

	#[ORM\Column(name: 'path_prefix', type: Types::STRING, length: 255, nullable: true)]
	private ?string $pathPrefix = null;

	#[ORM\Column(name: 'cadence_days', type: Types::INTEGER)]
	private int $cadenceDays = 90;

	#[ORM\Column(name: 'assignee_type', type: Types::STRING, length: 16)]
	private string $assigneeType = self::ASSIGNEE_ROLE;

	#[ORM\Column(name: 'assignee_role_key', type: Types::STRING, length: 128, nullable: true)]
	private ?string $assigneeRoleKey = 'ROLE_EDITOR';

	#[ORM\Column(name: 'assignee_user_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $assigneeUserId = null;

	#[ORM\Column(type: Types::INTEGER)]
	private int $priority = 100;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $name, int $cadenceDays = 90)
	{
		$this->siteId = $siteId;
		$this->name = substr(trim($name), 0, 120);
		$this->cadenceDays = max(1, min(3650, $cadenceDays));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $v): self
	{
		$this->name = substr(trim($v), 0, 120);

		return $this->touch();
	}

	public function getContentType(): string
	{
		return $this->contentType;
	}

	public function setContentType(string $v): self
	{
		$trimmed = strtolower(trim($v));
		$this->contentType = '' !== $trimmed ? $trimmed : '*';

		return $this->touch();
	}

	public function getPathPrefix(): ?string
	{
		return $this->pathPrefix;
	}

	public function setPathPrefix(?string $v): self
	{
		if (null === $v || '' === trim($v)) {
			$this->pathPrefix = null;
		} else {
			$normalized = '/'.ltrim(trim($v), '/');
			$this->pathPrefix = substr($normalized, 0, 255);
		}

		return $this->touch();
	}

	public function getCadenceDays(): int
	{
		return $this->cadenceDays;
	}

	public function setCadenceDays(int $v): self
	{
		$this->cadenceDays = max(1, min(3650, $v));

		return $this->touch();
	}

	public function getAssigneeType(): string
	{
		return $this->assigneeType;
	}

	public function setAssigneeType(string $v): self
	{
		$this->assigneeType = self::ASSIGNEE_USER === $v ? self::ASSIGNEE_USER : self::ASSIGNEE_ROLE;

		return $this->touch();
	}

	public function getAssigneeRoleKey(): ?string
	{
		return $this->assigneeRoleKey;
	}

	public function setAssigneeRoleKey(?string $v): self
	{
		$this->assigneeRoleKey = null !== $v && '' !== trim($v) ? strtoupper(trim($v)) : null;

		return $this->touch();
	}

	public function getAssigneeUserId(): ?int
	{
		return null === $this->assigneeUserId ? null : (int) $this->assigneeUserId;
	}

	public function setAssigneeUserId(?int $v): self
	{
		$this->assigneeUserId = $v;

		return $this->touch();
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $v): self
	{
		$this->priority = $v;

		return $this->touch();
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $v): self
	{
		$this->enabled = $v;

		return $this->touch();
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	private function touch(): self
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'name' => $this->name,
			'contentType' => $this->contentType,
			'pathPrefix' => $this->pathPrefix,
			'cadenceDays' => $this->cadenceDays,
			'assigneeType' => $this->assigneeType,
			'assigneeRoleKey' => $this->assigneeRoleKey,
			'assigneeUserId' => $this->getAssigneeUserId(),
			'priority' => $this->priority,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
