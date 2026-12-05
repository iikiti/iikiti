<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\ConnectedAccountSiteLinkRepository;

/**
 * Links a global ConnectedAccount to a specific Site with a selected external
 * resource (e.g., GA4 Measurement ID or GTM Container) and optional `<head>` tag injection.
 */
#[ORM\Entity(repositoryClass: ConnectedAccountSiteLinkRepository::class)]
#[ORM\Table(name: 'connected_account_site_links')]
class ConnectedAccountSiteLink
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'account_id', type: Types::BIGINT)]
	private int $accountId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'resource_type', type: Types::STRING, length: 64)]
	private string $resourceType;

	#[ORM\Column(name: 'resource_id', type: Types::STRING, length: 255)]
	private string $resourceId;

	#[ORM\Column(name: 'resource_label', type: Types::STRING, length: 200)]
	private string $resourceLabel;

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'resource_metadata', type: Types::JSON, options: ['jsonb' => true])]
	private array $resourceMetadata = [];

	#[ORM\Column(name: 'inject_head_tag', type: Types::BOOLEAN)]
	private bool $injectHeadTag = false;

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'head_tag_options', type: Types::JSON, options: ['jsonb' => true])]
	private array $headTagOptions = ['requireConsent' => true, 'consentCategory' => 'analytics'];

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string,mixed> $resourceMetadata
	 */
	public function __construct(
		int $accountId,
		int $siteId,
		string $resourceType,
		string $resourceId,
		string $resourceLabel,
		array $resourceMetadata = [],
	) {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->accountId = $accountId;
		$this->siteId = $siteId;
		$this->resourceType = trim($resourceType);
		$this->resourceId = trim($resourceId);
		$this->resourceLabel = mb_substr(trim($resourceLabel), 0, 200);
		$this->resourceMetadata = $resourceMetadata;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getAccountId(): int
	{
		return $this->accountId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getResourceType(): string
	{
		return $this->resourceType;
	}

	public function getResourceId(): string
	{
		return $this->resourceId;
	}

	public function getResourceLabel(): string
	{
		return $this->resourceLabel;
	}

	public function setResourceLabel(string $resourceLabel): self
	{
		$this->resourceLabel = mb_substr(trim($resourceLabel), 0, 200);
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getResourceMetadata(): array
	{
		return $this->resourceMetadata;
	}

	/** @param array<string,mixed> $resourceMetadata */
	public function setResourceMetadata(array $resourceMetadata): self
	{
		$this->resourceMetadata = $resourceMetadata;
		$this->touch();

		return $this;
	}

	public function isInjectHeadTag(): bool
	{
		return $this->injectHeadTag;
	}

	public function setInjectHeadTag(bool $injectHeadTag): self
	{
		$this->injectHeadTag = $injectHeadTag;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getHeadTagOptions(): array
	{
		return $this->headTagOptions;
	}

	/** @param array<string,mixed> $headTagOptions */
	public function setHeadTagOptions(array $headTagOptions): self
	{
		$this->headTagOptions = $headTagOptions;
		$this->touch();

		return $this;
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

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'accountId' => $this->accountId,
			'siteId' => $this->siteId,
			'resourceType' => $this->resourceType,
			'resourceId' => $this->resourceId,
			'resourceLabel' => $this->resourceLabel,
			'resourceMetadata' => $this->resourceMetadata,
			'injectHeadTag' => $this->injectHeadTag,
			'headTagOptions' => $this->headTagOptions,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
