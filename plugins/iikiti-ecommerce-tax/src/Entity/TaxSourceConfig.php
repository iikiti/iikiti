<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_tax_source_configs')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_tax_source_site_code', columns: ['site_id', 'source_code'])]
class TaxSourceConfig
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'source_code', type: Types::STRING, length: 64)]
	private string $sourceCode;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'endpoint_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $endpointUrl = null;

	#[ORM\Column(name: 'check_interval_hours', type: Types::INTEGER)]
	private int $checkIntervalHours = 24;

	#[ORM\Column(name: 'etag', type: Types::STRING, length: 255, nullable: true)]
	private ?string $etag = null;

	#[ORM\Column(name: 'last_modified_header', type: Types::STRING, length: 128, nullable: true)]
	private ?string $lastModifiedHeader = null;

	#[ORM\Column(name: 'dataset_version', type: Types::STRING, length: 64, nullable: true)]
	private ?string $datasetVersion = null;

	#[ORM\Column(name: 'last_checked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastCheckedAt = null;

	#[ORM\Column(name: 'last_synced_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastSyncedAt = null;

	#[ORM\Column(name: 'last_status', type: Types::STRING, length: 32, nullable: true)]
	private ?string $lastStatus = null;

	#[ORM\Column(name: 'last_error', type: Types::TEXT, nullable: true)]
	private ?string $lastError = null;

	public function __construct(int $siteId, string $sourceCode)
	{
		$this->siteId = $siteId;
		$this->sourceCode = substr(trim($sourceCode), 0, 64);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSourceCode(): string
	{
		return $this->sourceCode;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;

		return $this;
	}

	public function getEndpointUrl(): ?string
	{
		return $this->endpointUrl;
	}

	public function setEndpointUrl(?string $endpointUrl): self
	{
		$this->endpointUrl = null !== $endpointUrl ? substr(trim($endpointUrl), 0, 512) : null;

		return $this;
	}

	public function getCheckIntervalHours(): int
	{
		return $this->checkIntervalHours;
	}

	public function setCheckIntervalHours(int $hours): self
	{
		$this->checkIntervalHours = max(1, min(720, $hours));

		return $this;
	}

	public function getEtag(): ?string
	{
		return $this->etag;
	}

	public function setEtag(?string $etag): self
	{
		$this->etag = $etag;

		return $this;
	}

	public function getLastModifiedHeader(): ?string
	{
		return $this->lastModifiedHeader;
	}

	public function setLastModifiedHeader(?string $header): self
	{
		$this->lastModifiedHeader = $header;

		return $this;
	}

	public function getDatasetVersion(): ?string
	{
		return $this->datasetVersion;
	}

	public function setDatasetVersion(?string $version): self
	{
		$this->datasetVersion = $version;

		return $this;
	}

	public function getLastCheckedAt(): ?\DateTimeImmutable
	{
		return $this->lastCheckedAt;
	}

	public function setLastCheckedAt(?\DateTimeImmutable $at): self
	{
		$this->lastCheckedAt = $at;

		return $this;
	}

	public function getLastSyncedAt(): ?\DateTimeImmutable
	{
		return $this->lastSyncedAt;
	}

	public function setLastSyncedAt(?\DateTimeImmutable $at): self
	{
		$this->lastSyncedAt = $at;

		return $this;
	}

	public function getLastStatus(): ?string
	{
		return $this->lastStatus;
	}

	public function setLastStatus(?string $status): self
	{
		$this->lastStatus = $status;

		return $this;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function setLastError(?string $error): self
	{
		$this->lastError = $error;

		return $this;
	}
}
