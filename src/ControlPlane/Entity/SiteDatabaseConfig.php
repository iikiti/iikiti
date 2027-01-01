<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Standalone Control Plane entity storing encrypted per-site PostgreSQL
 * connection parameters for automated schema bootstrapping and teardown.
 *
 * Password material is stored encrypted via `SecretsKeyring` and never exposed
 * in API responses, logs, or pipeline payloads.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cp_site_database_configs')]
#[ORM\UniqueConstraint(name: 'uniq_cp_site_db_configs_site_id', columns: ['site_id'])]
class SiteDatabaseConfig
{
	public const STATUS_UNVERIFIED = 'unverified';
	public const STATUS_VERIFIED = 'verified';
	public const STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null; // @phpstan-ignore property.unusedType, property.unusedType

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 32, options: ['default' => 'pgsql'])]
	private string $driver = 'pgsql';

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $host;

	#[ORM\Column(type: Types::INTEGER, options: ['default' => 5432])]
	private int $port = 5432;

	#[ORM\Column(name: 'database_name', type: Types::STRING, length: 128)]
	private string $databaseName;

	#[ORM\Column(type: Types::STRING, length: 128)]
	private string $username;

	#[ORM\Column(name: 'password_encrypted', type: Types::TEXT, nullable: true)]
	private ?string $passwordEncrypted = null;

	#[ORM\Column(name: 'password_key_id', type: Types::STRING, length: 64, nullable: true)]
	private ?string $passwordKeyId = null;

	#[ORM\Column(name: 'schema_name', type: Types::STRING, length: 64, options: ['default' => 'public'])]
	private string $schemaName = 'public';

	#[ORM\Column(name: 'ssl_mode', type: Types::STRING, length: 32, options: ['default' => 'prefer'])]
	private string $sslMode = 'prefer';

	#[ORM\Column(name: 'table_prefix', type: Types::STRING, length: 64)]
	private string $tablePrefix;

	#[ORM\Column(name: 'connection_status', type: Types::STRING, length: 32, options: ['default' => self::STATUS_UNVERIFIED])]
	private string $connectionStatus = self::STATUS_UNVERIFIED;

	#[ORM\Column(name: 'last_verified_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastVerifiedAt = null;

	#[ORM\Column(name: 'last_error', type: Types::TEXT, nullable: true)]
	private ?string $lastError = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $siteId,
		string $host,
		int $port,
		string $databaseName,
		string $username,
		string $schemaName = 'public',
		string $sslMode = 'prefer',
	) {
		$this->siteId = $siteId;
		$this->host = trim($host);
		$this->port = $port;
		$this->databaseName = trim($databaseName);
		$this->username = trim($username);
		$this->schemaName = trim($schemaName);
		$this->sslMode = trim($sslMode);
		$this->tablePrefix = sprintf('site_%d_', $siteId);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getDriver(): string
	{
		return $this->driver;
	}

	public function setDriver(string $driver): self
	{
		$this->driver = $driver;
		$this->touch();

		return $this;
	}

	public function getHost(): string
	{
		return $this->host;
	}

	public function setHost(string $host): self
	{
		$this->host = trim($host);
		$this->touch();

		return $this;
	}

	public function getPort(): int
	{
		return $this->port;
	}

	public function setPort(int $port): self
	{
		$this->port = $port;
		$this->touch();

		return $this;
	}

	public function getDatabaseName(): string
	{
		return $this->databaseName;
	}

	public function setDatabaseName(string $databaseName): self
	{
		$this->databaseName = trim($databaseName);
		$this->touch();

		return $this;
	}

	public function getUsername(): string
	{
		return $this->username;
	}

	public function setUsername(string $username): self
	{
		$this->username = trim($username);
		$this->touch();

		return $this;
	}

	public function getPasswordEncrypted(): ?string
	{
		return $this->passwordEncrypted;
	}

	public function getPasswordKeyId(): ?string
	{
		return $this->passwordKeyId;
	}

	public function hasPassword(): bool
	{
		return null !== $this->passwordEncrypted && '' !== $this->passwordEncrypted;
	}

	public function setEncryptedPassword(?string $keyId, ?string $encrypted): self
	{
		$this->passwordKeyId = $keyId;
		$this->passwordEncrypted = $encrypted;
		$this->touch();

		return $this;
	}

	public function getSchemaName(): string
	{
		return $this->schemaName;
	}

	public function setSchemaName(string $schemaName): self
	{
		$this->schemaName = trim($schemaName);
		$this->touch();

		return $this;
	}

	public function getSslMode(): string
	{
		return $this->sslMode;
	}

	public function setSslMode(string $sslMode): self
	{
		$this->sslMode = trim($sslMode);
		$this->touch();

		return $this;
	}

	public function getTablePrefix(): string
	{
		return $this->tablePrefix;
	}

	public function getConnectionStatus(): string
	{
		return $this->connectionStatus;
	}

	public function getLastVerifiedAt(): ?\DateTimeImmutable
	{
		return $this->lastVerifiedAt;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function markVerified(): self
	{
		$this->connectionStatus = self::STATUS_VERIFIED;
		$this->lastVerifiedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->lastError = null;
		$this->touch();

		return $this;
	}

	public function markFailed(string $error): self
	{
		$this->connectionStatus = self::STATUS_FAILED;
		$this->lastError = mb_substr($error, 0, 2000);
		$this->touch();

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

	/** @return array<string, mixed> */
	public function toPublicArray(): array
	{
		return [
			'siteId' => $this->siteId,
			'driver' => $this->driver,
			'host' => $this->host,
			'port' => $this->port,
			'databaseName' => $this->databaseName,
			'username' => $this->username,
			'hasPassword' => $this->hasPassword(),
			'schemaName' => $this->schemaName,
			'sslMode' => $this->sslMode,
			'tablePrefix' => $this->tablePrefix,
			'connectionStatus' => $this->connectionStatus,
			'lastVerifiedAt' => $this->lastVerifiedAt?->format(\DateTimeInterface::ATOM),
			'lastError' => $this->lastError,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}

	private function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}
}
