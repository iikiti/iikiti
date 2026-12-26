<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_consent_drift_issues')]
#[ORM\UniqueConstraint(name: 'uniq_ch_drift_issues_site_fp', columns: ['site_id', 'fingerprint'])]
#[ORM\Index(name: 'idx_ch_drift_issues_site_status_sev', columns: ['site_id', 'status', 'severity'])]
#[ORM\Index(name: 'idx_ch_drift_issues_site_last_seen', columns: ['site_id', 'last_detected_at'])]
class ContentHealthConsentDriftIssue
{
	public const TYPE_UNDECLARED_COOKIE = 'undeclared_cookie';
	public const TYPE_UNDECLARED_STORAGE_KEY = 'undeclared_storage_key';
	public const TYPE_UNDECLARED_SCRIPT_ORIGIN = 'undeclared_script_origin';
	public const TYPE_UNDECLARED_EMBED_ORIGIN = 'undeclared_embed_origin';
	public const TYPE_UNDECLARED_CONNECT_ORIGIN = 'undeclared_connect_origin';
	public const TYPE_CSP_VIOLATION_DRIFT = 'csp_violation_drift';
	public const TYPE_INLINE_TRACKER_LOADER = 'inline_tracker_loader';

	public const SEVERITY_CRITICAL = 'critical';
	public const SEVERITY_HIGH = 'high';
	public const SEVERITY_MEDIUM = 'medium';
	public const SEVERITY_LOW = 'low';

	public const STATUS_OPEN = 'open';
	public const STATUS_ACKNOWLEDGED = 'acknowledged';
	public const STATUS_RESOLVED = 'resolved';
	public const STATUS_FALSE_POSITIVE = 'false_positive';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'fingerprint', type: Types::STRING, length: 64)]
	private string $fingerprint;

	#[ORM\Column(name: 'finding_type', type: Types::STRING, length: 48)]
	private string $findingType;

	#[ORM\Column(name: 'severity', type: Types::STRING, length: 16)]
	private string $severity = self::SEVERITY_MEDIUM;

	#[ORM\Column(name: 'identifier', type: Types::STRING, length: 512)]
	private string $identifier;

	#[ORM\Column(name: 'origin', type: Types::STRING, length: 255, nullable: true)]
	private ?string $origin = null;

	/** @var list<string> */
	#[ORM\Column(name: 'source_signals', type: Types::JSON)]
	private array $sourceSignals = [];

	/** @var list<string> */
	#[ORM\Column(name: 'affected_paths', type: Types::JSON)]
	private array $affectedPaths = [];

	#[ORM\Column(name: 'csp_violation_count', type: Types::INTEGER)]
	private int $cspViolationCount = 0;

	#[ORM\Column(name: 'matched_known_vendor', type: Types::STRING, length: 120, nullable: true)]
	private ?string $matchedKnownVendor = null;

	#[ORM\Column(name: 'remediation_hint', type: Types::TEXT)]
	private string $remediationHint = '';

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = self::STATUS_OPEN;

	#[ORM\Column(name: 'missed_scans', type: Types::INTEGER)]
	private int $missedScans = 0;

	#[ORM\Column(name: 'workflow_instance_id', type: Types::BIGINT, nullable: true)]
	private ?int $workflowInstanceId = null;

	#[ORM\Column(name: 'first_detected_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $firstDetectedAt;

	#[ORM\Column(name: 'last_detected_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $lastDetectedAt;

	#[ORM\Column(name: 'resolved_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $resolvedAt = null;

	#[ORM\Column(name: 'resolution_note', type: Types::TEXT, nullable: true)]
	private ?string $resolutionNote = null;

	#[ORM\Column(name: 'resolved_by_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $resolvedByUserId = null;

	public function __construct(
		int $siteId,
		string $fingerprint,
		string $findingType,
		string $identifier,
		?string $origin = null,
	) {
		$now = new \DateTimeImmutable();
		$this->siteId = $siteId;
		$this->fingerprint = $fingerprint;
		$this->findingType = $findingType;
		$this->identifier = mb_substr($identifier, 0, 512);
		$this->origin = null !== $origin ? mb_substr($origin, 0, 255) : null;
		$this->firstDetectedAt = $now;
		$this->lastDetectedAt = $now;
	}

	public static function computeFingerprint(int $siteId, string $findingType, string $identifier, ?string $origin): string
	{
		return hash('sha256', implode('|', [
			(string) $siteId,
			strtolower(trim($findingType)),
			strtolower(trim($identifier)),
			strtolower(trim($origin ?? '')),
		]));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getFingerprint(): string
	{
		return $this->fingerprint;
	}

	public function getFindingType(): string
	{
		return $this->findingType;
	}

	public function getSeverity(): string
	{
		return $this->severity;
	}

	public function setSeverity(string $severity): void
	{
		$this->severity = $severity;
	}

	public function getIdentifier(): string
	{
		return $this->identifier;
	}

	public function getOrigin(): ?string
	{
		return $this->origin;
	}

	/**
	 * @return list<string>
	 */
	public function getSourceSignals(): array
	{
		return $this->sourceSignals;
	}

	/**
	 * @param list<string> $sourceSignals
	 */
	public function setSourceSignals(array $sourceSignals): void
	{
		$this->sourceSignals = array_values(array_unique($sourceSignals));
	}

	/**
	 * @return list<string>
	 */
	public function getAffectedPaths(): array
	{
		return $this->affectedPaths;
	}

	/**
	 * @param list<string> $affectedPaths
	 */
	public function setAffectedPaths(array $affectedPaths): void
	{
		$this->affectedPaths = array_slice(array_values(array_unique($affectedPaths)), 0, 20);
	}

	public function getCspViolationCount(): int
	{
		return $this->cspViolationCount;
	}

	public function setCspViolationCount(int $cspViolationCount): void
	{
		$this->cspViolationCount = $cspViolationCount;
	}

	public function getMatchedKnownVendor(): ?string
	{
		return $this->matchedKnownVendor;
	}

	public function setMatchedKnownVendor(?string $matchedKnownVendor): void
	{
		$this->matchedKnownVendor = null !== $matchedKnownVendor ? mb_substr($matchedKnownVendor, 0, 120) : null;
	}

	public function getRemediationHint(): string
	{
		return $this->remediationHint;
	}

	public function setRemediationHint(string $remediationHint): void
	{
		$this->remediationHint = $remediationHint;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): void
	{
		$this->status = $status;
	}

	public function getMissedScans(): int
	{
		return $this->missedScans;
	}

	public function setMissedScans(int $missedScans): void
	{
		$this->missedScans = max(0, $missedScans);
	}

	public function getWorkflowInstanceId(): ?int
	{
		return $this->workflowInstanceId;
	}

	public function setWorkflowInstanceId(?int $workflowInstanceId): void
	{
		$this->workflowInstanceId = $workflowInstanceId;
	}

	public function getFirstDetectedAt(): \DateTimeImmutable
	{
		return $this->firstDetectedAt;
	}

	public function getLastDetectedAt(): \DateTimeImmutable
	{
		return $this->lastDetectedAt;
	}

	public function setLastDetectedAt(\DateTimeImmutable $lastDetectedAt): void
	{
		$this->lastDetectedAt = $lastDetectedAt;
	}

	public function getResolvedAt(): ?\DateTimeImmutable
	{
		return $this->resolvedAt;
	}

	public function setResolvedAt(?\DateTimeImmutable $resolvedAt): void
	{
		$this->resolvedAt = $resolvedAt;
	}

	public function getResolutionNote(): ?string
	{
		return $this->resolutionNote;
	}

	public function setResolutionNote(?string $resolutionNote): void
	{
		$this->resolutionNote = $resolutionNote;
	}

	public function getResolvedByUserId(): ?int
	{
		return $this->resolvedByUserId;
	}

	public function setResolvedByUserId(?int $resolvedByUserId): void
	{
		$this->resolvedByUserId = $resolvedByUserId;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'fingerprint' => $this->fingerprint,
			'findingType' => $this->findingType,
			'severity' => $this->severity,
			'identifier' => $this->identifier,
			'origin' => $this->origin,
			'sourceSignals' => $this->sourceSignals,
			'affectedPaths' => $this->affectedPaths,
			'cspViolationCount' => $this->cspViolationCount,
			'matchedKnownVendor' => $this->matchedKnownVendor,
			'remediationHint' => $this->remediationHint,
			'status' => $this->status,
			'workflowInstanceId' => $this->workflowInstanceId,
			'firstDetectedAt' => $this->firstDetectedAt->format(\DateTimeInterface::ATOM),
			'lastDetectedAt' => $this->lastDetectedAt->format(\DateTimeInterface::ATOM),
			'resolvedAt' => $this->resolvedAt?->format(\DateTimeInterface::ATOM),
			'resolutionNote' => $this->resolutionNote,
			'resolvedByUserId' => $this->resolvedByUserId,
		];
	}
}
