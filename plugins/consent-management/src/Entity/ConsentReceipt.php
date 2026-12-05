<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\ConsentManagement\Repository\ConsentReceiptRepository;

/**
 * Append-only immutable proof-of-consent ledger entry.
 */
#[ORM\Entity(repositoryClass: ConsentReceiptRepository::class)]
#[ORM\Table(name: 'consent_receipts')]
#[ORM\UniqueConstraint(name: 'uniq_consent_receipts_proof_token', columns: ['proof_token'])]
#[ORM\Index(name: 'idx_consent_receipts_group_created', columns: ['consent_group_id', 'created_at'])]
#[ORM\Index(name: 'idx_consent_receipts_site_created', columns: ['site_id', 'created_at'])]
#[ORM\Index(name: 'idx_consent_receipts_user_id', columns: ['user_id'])]
#[ORM\Index(name: 'idx_consent_receipts_subject_id', columns: ['subject_id'])]
class ConsentReceipt
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'consent_record_id', type: Types::BIGINT, nullable: true)]
	private ?int $consentRecordId = null;

	#[ORM\Column(name: 'consent_group_id', type: Types::BIGINT)]
	private int $consentGroupId = 0;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId = 0;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'subject_id', type: Types::STRING, length: 128, nullable: true)]
	private ?string $subjectId = null;

	#[ORM\Column(name: 'event_type', type: Types::STRING, length: 24)]
	private string $eventType;

	#[ORM\Column(name: 'proof_token', type: Types::STRING, length: 64)]
	private string $proofToken;

	#[ORM\Column(name: 'policy_version', type: Types::INTEGER)]
	private int $policyVersion = 1;

	/** @var array<string,bool> */
	#[ORM\Column(name: 'categories_json', type: Types::JSON)]
	private array $categories = [];

	/** @var array<string,bool> */
	#[ORM\Column(name: 'services_json', type: Types::JSON)]
	private array $services = [];

	/** @var array<int,bool> */
	#[ORM\Column(name: 'vendors_json', type: Types::JSON)]
	private array $vendors = [];

	#[ORM\Column(name: 'legal_framework', type: Types::STRING, length: 32)]
	private string $legalFramework = 'default';

	#[ORM\Column(name: 'geo_country', type: Types::STRING, length: 8, nullable: true)]
	private ?string $geoCountry = null;

	#[ORM\Column(name: 'geo_region', type: Types::STRING, length: 16, nullable: true)]
	private ?string $geoRegion = null;

	/** @var array{gpc?:bool,dnt?:bool} */
	#[ORM\Column(name: 'signals_json', type: Types::JSON)]
	private array $signals = [];

	#[ORM\Column(name: 'gpp_string', type: Types::TEXT, nullable: true)]
	private ?string $gppString = null;

	#[ORM\Column(name: 'tc_string', type: Types::TEXT, nullable: true)]
	private ?string $tcString = null;

	#[ORM\Column(name: 'usp_string', type: Types::STRING, length: 16, nullable: true)]
	private ?string $uspString = null;

	#[ORM\Column(name: 'banner_copy_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $bannerCopyHash = null;

	#[ORM\Column(name: 'ip_address', type: Types::STRING, length: 128, nullable: true)]
	private ?string $ipAddress = null;

	#[ORM\Column(name: 'user_agent', type: Types::TEXT, nullable: true)]
	private ?string $userAgent = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param array<string,bool>         $categories
	 * @param array<string,bool>         $services
	 * @param array<int,bool>            $vendors
	 * @param array{gpc?:bool,dnt?:bool} $signals
	 */
	public function __construct(
		?int $consentRecordId,
		int $consentGroupId,
		int $siteId,
		?int $userId,
		?string $subjectId,
		string $eventType,
		string $proofToken,
		int $policyVersion,
		array $categories,
		array $services,
		array $vendors,
		string $legalFramework,
		?string $geoCountry,
		?string $geoRegion,
		array $signals,
		?string $gppString,
		?string $tcString,
		?string $uspString,
		?string $bannerCopyHash,
		?string $ipAddress,
		?string $userAgent,
	) {
		$this->consentRecordId = $consentRecordId;
		$this->consentGroupId = $consentGroupId;
		$this->siteId = $siteId;
		$this->userId = $userId;
		$this->subjectId = $subjectId;
		$this->eventType = $eventType;
		$this->proofToken = $proofToken;
		$this->policyVersion = $policyVersion;
		$this->categories = $categories;
		$this->services = $services;
		$this->vendors = $vendors;
		$this->legalFramework = $legalFramework;
		$this->geoCountry = $geoCountry;
		$this->geoRegion = $geoRegion;
		$this->signals = $signals;
		$this->gppString = $gppString;
		$this->tcString = $tcString;
		$this->uspString = $uspString;
		$this->bannerCopyHash = $bannerCopyHash;
		$this->ipAddress = $ipAddress;
		$this->userAgent = $userAgent;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getConsentRecordId(): ?int
	{
		return $this->consentRecordId;
	}

	public function getConsentGroupId(): int
	{
		return $this->consentGroupId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getSubjectId(): ?string
	{
		return $this->subjectId;
	}

	public function getEventType(): string
	{
		return $this->eventType;
	}

	public function getProofToken(): string
	{
		return $this->proofToken;
	}

	public function getPolicyVersion(): int
	{
		return $this->policyVersion;
	}

	/** @return array<string,bool> */
	public function getCategories(): array
	{
		return $this->categories;
	}

	/** @return array<string,bool> */
	public function getServices(): array
	{
		return $this->services;
	}

	/** @return array<int,bool> */
	public function getVendors(): array
	{
		return $this->vendors;
	}

	public function getLegalFramework(): string
	{
		return $this->legalFramework;
	}

	public function getGeoCountry(): ?string
	{
		return $this->geoCountry;
	}

	public function getGeoRegion(): ?string
	{
		return $this->geoRegion;
	}

	/** @return array{gpc?:bool,dnt?:bool} */
	public function getSignals(): array
	{
		return $this->signals;
	}

	public function getGppString(): ?string
	{
		return $this->gppString;
	}

	public function getTcString(): ?string
	{
		return $this->tcString;
	}

	public function getUspString(): ?string
	{
		return $this->uspString;
	}

	public function getBannerCopyHash(): ?string
	{
		return $this->bannerCopyHash;
	}

	public function getIpAddress(): ?string
	{
		return $this->ipAddress;
	}

	public function getUserAgent(): ?string
	{
		return $this->userAgent;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string,mixed> */
	public function toReceiptArray(): array
	{
		return [
			'id' => $this->id,
			'proofToken' => $this->proofToken,
			'eventType' => $this->eventType,
			'consentGroupId' => $this->consentGroupId,
			'siteId' => $this->siteId,
			'userId' => $this->userId,
			'subjectId' => $this->subjectId,
			'policyVersion' => $this->policyVersion,
			'categories' => $this->categories,
			'services' => $this->services,
			'vendors' => $this->vendors,
			'legalFramework' => $this->legalFramework,
			'geoCountry' => $this->geoCountry,
			'geoRegion' => $this->geoRegion,
			'signals' => $this->signals,
			'gppString' => $this->gppString,
			'tcString' => $this->tcString,
			'uspString' => $this->uspString,
			'bannerCopyHash' => $this->bannerCopyHash,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
