<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\Extension\ConsentManagement\Repository\ConsentRecordRepository;

/**
 * Authoritative current consent state per (consent_group_id, user_id) or
 * (consent_group_id, subject_id).
 */
#[ORM\Entity(repositoryClass: ConsentRecordRepository::class)]
#[ORM\Table(name: 'consent_records')]
#[ORM\Index(name: 'idx_consent_records_group_user', columns: ['consent_group_id', 'user_id'])]
#[ORM\Index(name: 'idx_consent_records_group_subject', columns: ['consent_group_id', 'subject_id'])]
#[ORM\Index(name: 'idx_consent_records_site_id', columns: ['site_id'])]
#[ORM\Index(name: 'idx_consent_records_expires_at', columns: ['expires_at'])]
class ConsentRecord
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'consent_group_id', type: Types::BIGINT)]
	private int $consentGroupId = 0;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId = 0;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'subject_id', type: Types::STRING, length: 128, nullable: true)]
	private ?string $subjectId = null;

	#[ORM\Column(name: 'policy_version', type: Types::INTEGER)]
	private int $policyVersion = 1;

	/** @var array<string,bool> */
	#[ORM\Column(name: 'categories_json', type: Types::JSON)]
	private array $categories = [ConsentCategory::NECESSARY => true];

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

	#[ORM\Column(name: 'latest_proof_token', type: Types::STRING, length: 64)]
	private string $latestProofToken = '';

	#[ORM\Column(name: 'consented_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $consentedAt;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct()
	{
		$now = new \DateTimeImmutable();
		$this->consentedAt = $now;
		$this->expiresAt = $now->modify('+365 days');
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getConsentGroupId(): int
	{
		return $this->consentGroupId;
	}

	public function setConsentGroupId(int $consentGroupId): void
	{
		$this->consentGroupId = $consentGroupId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function setSiteId(int $siteId): void
	{
		$this->siteId = $siteId;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function setUserId(?int $userId): void
	{
		$this->userId = $userId;
	}

	public function getSubjectId(): ?string
	{
		return $this->subjectId;
	}

	public function setSubjectId(?string $subjectId): void
	{
		$this->subjectId = $subjectId;
	}

	public function getPolicyVersion(): int
	{
		return $this->policyVersion;
	}

	public function setPolicyVersion(int $policyVersion): void
	{
		$this->policyVersion = $policyVersion;
	}

	/** @return array<string,bool> */
	public function getCategories(): array
	{
		return $this->categories;
	}

	/** @param array<string,bool> $categories */
	public function setCategories(array $categories): void
	{
		$categories[ConsentCategory::NECESSARY] = true;
		$this->categories = $categories;
	}

	/** @return array<string,bool> */
	public function getServices(): array
	{
		return $this->services;
	}

	/** @param array<string,bool> $services */
	public function setServices(array $services): void
	{
		$this->services = $services;
	}

	/** @return array<int,bool> */
	public function getVendors(): array
	{
		return $this->vendors;
	}

	/** @param array<int,bool> $vendors */
	public function setVendors(array $vendors): void
	{
		$this->vendors = $vendors;
	}

	public function getLegalFramework(): string
	{
		return $this->legalFramework;
	}

	public function setLegalFramework(string $legalFramework): void
	{
		$this->legalFramework = $legalFramework;
	}

	public function getGeoCountry(): ?string
	{
		return $this->geoCountry;
	}

	public function setGeoCountry(?string $geoCountry): void
	{
		$this->geoCountry = $geoCountry;
	}

	public function getGeoRegion(): ?string
	{
		return $this->geoRegion;
	}

	public function setGeoRegion(?string $geoRegion): void
	{
		$this->geoRegion = $geoRegion;
	}

	/** @return array{gpc?:bool,dnt?:bool} */
	public function getSignals(): array
	{
		return $this->signals;
	}

	/** @param array{gpc?:bool,dnt?:bool} $signals */
	public function setSignals(array $signals): void
	{
		$this->signals = $signals;
	}

	public function getGppString(): ?string
	{
		return $this->gppString;
	}

	public function setGppString(?string $gppString): void
	{
		$this->gppString = $gppString;
	}

	public function getTcString(): ?string
	{
		return $this->tcString;
	}

	public function setTcString(?string $tcString): void
	{
		$this->tcString = $tcString;
	}

	public function getUspString(): ?string
	{
		return $this->uspString;
	}

	public function setUspString(?string $uspString): void
	{
		$this->uspString = $uspString;
	}

	public function getLatestProofToken(): string
	{
		return $this->latestProofToken;
	}

	public function setLatestProofToken(string $latestProofToken): void
	{
		$this->latestProofToken = $latestProofToken;
	}

	public function getConsentedAt(): \DateTimeImmutable
	{
		return $this->consentedAt;
	}

	public function setConsentedAt(\DateTimeImmutable $consentedAt): void
	{
		$this->consentedAt = $consentedAt;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(\DateTimeImmutable $expiresAt): void
	{
		$this->expiresAt = $expiresAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable();
	}

	public function isExpired(?\DateTimeImmutable $now = null): bool
	{
		return $this->expiresAt <= ($now ?? new \DateTimeImmutable());
	}
}
