<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\WebPush\Repository\WebPushTopicRepository;

#[ORM\Entity(repositoryClass: WebPushTopicRepository::class)]
#[ORM\Table(name: 'web_push_topics')]
#[ORM\UniqueConstraint(name: 'uq_web_push_topics_site_slug', columns: ['site_id', 'slug'])]
#[ORM\Index(name: 'idx_web_push_topics_site_enabled', columns: ['site_id', 'enabled'])]
class WebPushTopic
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'slug', type: Types::STRING, length: 64)]
	private string $slug;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'description', type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(name: 'consent_category', type: Types::STRING, length: 32)]
	private string $consentCategory = 'marketing';

	#[ORM\Column(name: 'is_default', type: Types::BOOLEAN)]
	private bool $isDefault = false;

	/** @var list<string> */
	#[ORM\Column(name: 'auto_publish_content_types', type: Types::JSON)]
	private array $autoPublishContentTypes = [];

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $slug, string $name, string $consentCategory = 'marketing')
	{
		$this->siteId = $siteId;
		$this->slug = $slug;
		$this->name = $name;
		$this->consentCategory = $consentCategory;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): static
	{
		$this->slug = $slug;

		return $this;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): static
	{
		$this->name = $name;

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): static
	{
		$this->description = $description;

		return $this;
	}

	public function getConsentCategory(): string
	{
		return $this->consentCategory;
	}

	public function setConsentCategory(string $consentCategory): static
	{
		$this->consentCategory = $consentCategory;

		return $this;
	}

	public function isDefault(): bool
	{
		return $this->isDefault;
	}

	public function setIsDefault(bool $isDefault): static
	{
		$this->isDefault = $isDefault;

		return $this;
	}

	/** @return list<string> */
	public function getAutoPublishContentTypes(): array
	{
		return $this->autoPublishContentTypes;
	}

	/** @param list<string> $autoPublishContentTypes */
	public function setAutoPublishContentTypes(array $autoPublishContentTypes): static
	{
		$this->autoPublishContentTypes = array_values(array_unique(array_map('strval', $autoPublishContentTypes)));

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): static
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
