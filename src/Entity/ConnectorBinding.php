<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\ConnectorBindingRepository;

/**
 * Site-scoped routing and configuration binding between a site, a connector plugin,
 * and a global ConnectedAccount. Never stores raw secrets (webhook signing secrets
 * are stored encrypted on the linked ConnectedAccount via SecretsApi).
 */
#[ORM\Entity(repositoryClass: ConnectorBindingRepository::class)]
#[ORM\Table(name: 'connector_bindings')]
#[ORM\Index(name: 'idx_connector_bindings_site_plugin_enabled', columns: ['site_id', 'plugin_slug', 'enabled'])]
#[ORM\Index(name: 'idx_connector_bindings_account', columns: ['connected_account_id'])]
class ConnectorBinding
{
	public const CATEGORY_CHAT = 'chat';
	public const CATEGORY_CRM = 'crm';
	public const CATEGORY_ACCOUNTING = 'accounting';

	public const DIRECTION_OUTBOUND = 'outbound';
	public const DIRECTION_INBOUND = 'inbound';
	public const DIRECTION_BIDIRECTIONAL = 'bidirectional';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'plugin_slug', type: Types::STRING, length: 80)]
	private string $pluginSlug;

	#[ORM\Column(name: 'connector_key', type: Types::STRING, length: 64)]
	private string $connectorKey;

	#[ORM\Column(name: 'connected_account_id', type: Types::BIGINT)]
	private int $connectedAccountId;

	#[ORM\Column(name: 'category', type: Types::STRING, length: 24)]
	private string $category;

	#[ORM\Column(name: 'direction', type: Types::STRING, length: 16)]
	private string $direction = self::DIRECTION_OUTBOUND;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 160)]
	private string $name;

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'config_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $configJson = [];

	/** @var array<string,string> */
	#[ORM\Column(name: 'field_mapping_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $fieldMappingJson = [];

	#[ORM\Column(name: 'last_sync_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastSyncAt = null;

	#[ORM\Column(name: 'last_status', type: Types::STRING, length: 32, nullable: true)]
	private ?string $lastStatus = null;

	#[ORM\Column(name: 'last_error', type: Types::STRING, length: 255, nullable: true)]
	private ?string $lastError = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $pluginSlug,
		string $connectorKey,
		int $connectedAccountId,
		string $category,
		string $name,
		string $direction = self::DIRECTION_OUTBOUND,
	) {
		$this->siteId = $siteId;
		$this->pluginSlug = mb_substr(trim($pluginSlug), 0, 80);
		$this->connectorKey = mb_substr(trim($connectorKey), 0, 64);
		$this->connectedAccountId = $connectedAccountId;
		$this->category = mb_substr(trim($category), 0, 24);
		$this->name = mb_substr(trim($name), 0, 160);
		$this->direction = mb_substr(trim($direction), 0, 16);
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

	public function getPluginSlug(): string
	{
		return $this->pluginSlug;
	}

	public function getConnectorKey(): string
	{
		return $this->connectorKey;
	}

	public function getConnectedAccountId(): int
	{
		return $this->connectedAccountId;
	}

	public function setConnectedAccountId(int $connectedAccountId): self
	{
		$this->connectedAccountId = $connectedAccountId;
		$this->touch();

		return $this;
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function getDirection(): string
	{
		return $this->direction;
	}

	public function setDirection(string $direction): self
	{
		$this->direction = mb_substr(trim($direction), 0, 16);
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

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = mb_substr(trim($name), 0, 160);
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getConfigJson(): array
	{
		return $this->configJson;
	}

	/** @param array<string,mixed> $configJson */
	public function setConfigJson(array $configJson): self
	{
		$this->configJson = $configJson;
		$this->touch();

		return $this;
	}

	/** @return array<string,string> */
	public function getFieldMappingJson(): array
	{
		return $this->fieldMappingJson;
	}

	/** @param array<string,string> $fieldMappingJson */
	public function setFieldMappingJson(array $fieldMappingJson): self
	{
		$this->fieldMappingJson = $fieldMappingJson;
		$this->touch();

		return $this;
	}

	public function getLastSyncAt(): ?\DateTimeImmutable
	{
		return $this->lastSyncAt;
	}

	public function getLastStatus(): ?string
	{
		return $this->lastStatus;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function recordSyncResult(string $status, ?string $error = null, ?\DateTimeImmutable $at = null): self
	{
		$this->lastStatus = mb_substr(trim($status), 0, 32);
		$this->lastError = null !== $error ? mb_substr(trim($error), 0, 255) : null;
		$this->lastSyncAt = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->touch();

		return $this;
	}

	public function getWebhookSecretKey(): string
	{
		return sprintf('connector.webhook_secret.%d', (int) $this->id);
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'pluginSlug' => $this->pluginSlug,
			'connectorKey' => $this->connectorKey,
			'connectedAccountId' => $this->connectedAccountId,
			'category' => $this->category,
			'direction' => $this->direction,
			'enabled' => $this->enabled,
			'name' => $this->name,
			'config' => $this->configJson,
			'fieldMapping' => $this->fieldMappingJson,
			'lastSyncAt' => $this->lastSyncAt?->format(\DateTimeInterface::ATOM),
			'lastStatus' => $this->lastStatus,
			'lastError' => $this->lastError,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
