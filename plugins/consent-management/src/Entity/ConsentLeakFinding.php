<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'consent_leak_findings')]
#[ORM\Index(name: 'idx_consent_leak_findings_scan_id', columns: ['scan_id'])]
#[ORM\Index(name: 'idx_consent_leak_findings_site_fp', columns: ['site_id', 'fingerprint'])]
#[ORM\Index(name: 'idx_consent_leak_findings_severity', columns: ['severity'])]
class ConsentLeakFinding
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'scan_id', type: Types::BIGINT, nullable: true)]
	private ?int $scanId = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 512)]
	private string $url;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $profile;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $layer;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $severity;

	#[ORM\Column(name: 'resource_type', type: Types::STRING, length: 32)]
	private string $resourceType;

	#[ORM\Column(type: Types::STRING, length: 512)]
	private string $identifier;

	#[ORM\Column(name: 'offending_plugin', type: Types::STRING, length: 64, nullable: true)]
	private ?string $offendingPlugin = null;

	#[ORM\Column(type: Types::TEXT)]
	private string $message;

	#[ORM\Column(type: Types::TEXT)]
	private string $remediation;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $fingerprint;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status = 'open';

	#[ORM\Column(name: 'first_seen_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $firstSeenAt;

	#[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $lastSeenAt;

	#[ORM\Column(type: Types::INTEGER)]
	private int $occurrences = 1;

	public function __construct(
		?int $scanId,
		int $siteId,
		string $url,
		string $profile,
		string $layer,
		string $severity,
		string $resourceType,
		string $identifier,
		?string $offendingPlugin,
		string $message,
		string $remediation,
	) {
		$this->scanId = $scanId;
		$this->siteId = $siteId;
		$this->url = $url;
		$this->profile = $profile;
		$this->layer = $layer;
		$this->severity = $severity;
		$this->resourceType = $resourceType;
		$this->identifier = $identifier;
		$this->offendingPlugin = $offendingPlugin;
		$this->message = $message;
		$this->remediation = $remediation;
		$this->fingerprint = hash('sha256', implode('|', [$siteId, $layer, $resourceType, $identifier]));
		$now = new \DateTimeImmutable();
		$this->firstSeenAt = $now;
		$this->lastSeenAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getScanId(): ?int
	{
		return $this->scanId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getSeverity(): string
	{
		return $this->severity;
	}

	public function getFingerprint(): string
	{
		return $this->fingerprint;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): void
	{
		$this->status = $status;
	}

	public function recordOccurrence(): void
	{
		++$this->occurrences;
		$this->lastSeenAt = new \DateTimeImmutable();
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'scanId' => $this->scanId,
			'siteId' => $this->siteId,
			'url' => $this->url,
			'profile' => $this->profile,
			'layer' => $this->layer,
			'severity' => $this->severity,
			'resourceType' => $this->resourceType,
			'identifier' => $this->identifier,
			'offendingPlugin' => $this->offendingPlugin,
			'message' => $this->message,
			'remediation' => $this->remediation,
			'fingerprint' => $this->fingerprint,
			'status' => $this->status,
			'occurrences' => $this->occurrences,
			'firstSeenAt' => $this->firstSeenAt->format(\DateTimeInterface::ATOM),
			'lastSeenAt' => $this->lastSeenAt->format(\DateTimeInterface::ATOM),
		];
	}
}
