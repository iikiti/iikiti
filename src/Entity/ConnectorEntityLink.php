<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\ConnectorEntityLinkRepository;

/**
 * Idempotent bi-directional mapping between a local iikiti entity and an external
 * CRM/accounting record, storing canonical payload hashes for loop prevention.
 */
#[ORM\Entity(repositoryClass: ConnectorEntityLinkRepository::class)]
#[ORM\Table(name: 'connector_entity_links')]
#[ORM\UniqueConstraint(
	name: 'uniq_conn_link_local',
	columns: ['site_id', 'connector_key', 'local_entity_type', 'local_entity_id', 'external_entity_type'],
)]
#[ORM\UniqueConstraint(
	name: 'uniq_conn_link_ext',
	columns: ['site_id', 'connector_key', 'external_entity_type', 'external_entity_id'],
)]
class ConnectorEntityLink
{
	public const STATE_SYNCED = 'synced';
	public const STATE_PAID_EXTERNALLY = 'paid_externally';
	public const STATE_VOIDED = 'voided';
	public const STATE_DISCREPANCY = 'discrepancy';
	public const STATE_ERROR = 'error';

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

	#[ORM\Column(name: 'local_entity_type', type: Types::STRING, length: 48)]
	private string $localEntityType;

	#[ORM\Column(name: 'local_entity_id', type: Types::STRING, length: 128)]
	private string $localEntityId;

	#[ORM\Column(name: 'external_entity_type', type: Types::STRING, length: 48)]
	private string $externalEntityType;

	#[ORM\Column(name: 'external_entity_id', type: Types::STRING, length: 191)]
	private string $externalEntityId;

	#[ORM\Column(name: 'external_version_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $externalVersionHash = null;

	#[ORM\Column(name: 'last_local_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $lastLocalHash = null;

	#[ORM\Column(name: 'sync_state', type: Types::STRING, length: 32)]
	private string $syncState = self::STATE_SYNCED;

	#[ORM\Column(name: 'last_error', type: Types::STRING, length: 255, nullable: true)]
	private ?string $lastError = null;

	#[ORM\Column(name: 'last_synced_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $lastSyncedAt;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $pluginSlug,
		string $connectorKey,
		string $localEntityType,
		string $localEntityId,
		string $externalEntityType,
		string $externalEntityId,
	) {
		$this->siteId = $siteId;
		$this->pluginSlug = mb_substr(trim($pluginSlug), 0, 80);
		$this->connectorKey = mb_substr(trim($connectorKey), 0, 64);
		$this->localEntityType = mb_substr(trim($localEntityType), 0, 48);
		$this->localEntityId = mb_substr(trim($localEntityId), 0, 128);
		$this->externalEntityType = mb_substr(trim($externalEntityType), 0, 48);
		$this->externalEntityId = mb_substr(trim($externalEntityId), 0, 191);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->lastSyncedAt = $now;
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

	public function getLocalEntityType(): string
	{
		return $this->localEntityType;
	}

	public function getLocalEntityId(): string
	{
		return $this->localEntityId;
	}

	public function getExternalEntityType(): string
	{
		return $this->externalEntityType;
	}

	public function getExternalEntityId(): string
	{
		return $this->externalEntityId;
	}

	public function setExternalEntityId(string $externalEntityId): self
	{
		$this->externalEntityId = mb_substr(trim($externalEntityId), 0, 191);
		$this->touch();

		return $this;
	}

	public function getExternalVersionHash(): ?string
	{
		return $this->externalVersionHash;
	}

	public function setExternalVersionHash(?string $hash): self
	{
		$this->externalVersionHash = null !== $hash ? mb_substr(trim($hash), 0, 64) : null;
		$this->touch();

		return $this;
	}

	public function getLastLocalHash(): ?string
	{
		return $this->lastLocalHash;
	}

	public function setLastLocalHash(?string $hash): self
	{
		$this->lastLocalHash = null !== $hash ? mb_substr(trim($hash), 0, 64) : null;
		$this->touch();

		return $this;
	}

	public function getSyncState(): string
	{
		return $this->syncState;
	}

	public function setSyncState(string $syncState, ?string $error = null): self
	{
		$this->syncState = mb_substr(trim($syncState), 0, 32);
		$this->lastError = null !== $error ? mb_substr(trim($error), 0, 255) : null;
		$this->lastSyncedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->touch();

		return $this;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function getLastSyncedAt(): \DateTimeImmutable
	{
		return $this->lastSyncedAt;
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
