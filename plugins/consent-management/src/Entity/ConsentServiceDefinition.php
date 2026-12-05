<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\ConsentManagement\Repository\ConsentServiceDefinitionRepository;

#[ORM\Entity(repositoryClass: ConsentServiceDefinitionRepository::class)]
#[ORM\Table(name: 'consent_services')]
#[ORM\UniqueConstraint(name: 'uniq_consent_services_group_key', columns: ['consent_group_id', 'service_key'])]
#[ORM\Index(name: 'idx_consent_services_category', columns: ['category'])]
class ConsentServiceDefinition
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'consent_group_id', type: Types::BIGINT, nullable: true)]
	private ?int $consentGroupId = null;

	#[ORM\Column(name: 'service_key', type: Types::STRING, length: 64)]
	private string $serviceKey;

	#[ORM\Column(type: Types::STRING, length: 160)]
	private string $name;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $category;

	#[ORM\Column(name: 'iab_vendor_id', type: Types::INTEGER, nullable: true)]
	private ?int $iabVendorId = null;

	/** @var list<int> */
	#[ORM\Column(name: 'iab_purpose_ids', type: Types::JSON)]
	private array $iabPurposeIds = [];

	/** @var list<string> */
	#[ORM\Column(type: Types::JSON)]
	private array $domains = [];

	/** @var list<string> */
	#[ORM\Column(name: 'script_patterns', type: Types::JSON)]
	private array $scriptPatterns = [];

	/** @var list<string> */
	#[ORM\Column(name: 'embed_patterns', type: Types::JSON)]
	private array $embedPatterns = [];

	/** @var list<array{namePattern:string,duration:string,purpose:string}> */
	#[ORM\Column(type: Types::JSON)]
	private array $cookies = [];

	/** @var list<string> */
	#[ORM\Column(name: 'storage_keys', type: Types::JSON)]
	private array $storageKeys = [];

	#[ORM\Column(name: 'privacy_policy_url', type: Types::STRING, length: 512, nullable: true)]
	private ?string $privacyPolicyUrl = null;

	#[ORM\Column(name: 'blocking_mode', type: Types::STRING, length: 16)]
	private string $blockingMode = 'all';

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $source = 'custom';

	public function __construct(string $serviceKey, string $name, string $category, ?int $consentGroupId = null)
	{
		$this->serviceKey = $serviceKey;
		$this->name = $name;
		$this->category = $category;
		$this->consentGroupId = $consentGroupId;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getConsentGroupId(): ?int
	{
		return $this->consentGroupId;
	}

	public function setConsentGroupId(?int $consentGroupId): void
	{
		$this->consentGroupId = $consentGroupId;
	}

	public function getServiceKey(): string
	{
		return $this->serviceKey;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): void
	{
		$this->name = $name;
	}

	public function getCategory(): string
	{
		return $this->category;
	}

	public function setCategory(string $category): void
	{
		$this->category = $category;
	}

	public function getIabVendorId(): ?int
	{
		return $this->iabVendorId;
	}

	public function setIabVendorId(?int $iabVendorId): void
	{
		$this->iabVendorId = $iabVendorId;
	}

	/** @return list<int> */
	public function getIabPurposeIds(): array
	{
		return $this->iabPurposeIds;
	}

	/** @param list<int> $iabPurposeIds */
	public function setIabPurposeIds(array $iabPurposeIds): void
	{
		$this->iabPurposeIds = $iabPurposeIds;
	}

	/** @return list<string> */
	public function getDomains(): array
	{
		return $this->domains;
	}

	/** @param list<string> $domains */
	public function setDomains(array $domains): void
	{
		$this->domains = $domains;
	}

	/** @return list<string> */
	public function getScriptPatterns(): array
	{
		return $this->scriptPatterns;
	}

	/** @param list<string> $scriptPatterns */
	public function setScriptPatterns(array $scriptPatterns): void
	{
		$this->scriptPatterns = $scriptPatterns;
	}

	/** @return list<string> */
	public function getEmbedPatterns(): array
	{
		return $this->embedPatterns;
	}

	/** @param list<string> $embedPatterns */
	public function setEmbedPatterns(array $embedPatterns): void
	{
		$this->embedPatterns = $embedPatterns;
	}

	/** @return list<array{namePattern:string,duration:string,purpose:string}> */
	public function getCookies(): array
	{
		return $this->cookies;
	}

	/** @param list<array{namePattern:string,duration:string,purpose:string}> $cookies */
	public function setCookies(array $cookies): void
	{
		$this->cookies = $cookies;
	}

	/** @return list<string> */
	public function getStorageKeys(): array
	{
		return $this->storageKeys;
	}

	/** @param list<string> $storageKeys */
	public function setStorageKeys(array $storageKeys): void
	{
		$this->storageKeys = $storageKeys;
	}

	public function getPrivacyPolicyUrl(): ?string
	{
		return $this->privacyPolicyUrl;
	}

	public function setPrivacyPolicyUrl(?string $privacyPolicyUrl): void
	{
		$this->privacyPolicyUrl = $privacyPolicyUrl;
	}

	public function getBlockingMode(): string
	{
		return $this->blockingMode;
	}

	public function setBlockingMode(string $blockingMode): void
	{
		$this->blockingMode = $blockingMode;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): void
	{
		$this->enabled = $enabled;
	}

	public function getSource(): string
	{
		return $this->source;
	}

	public function setSource(string $source): void
	{
		$this->source = $source;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'consentGroupId' => $this->consentGroupId,
			'serviceKey' => $this->serviceKey,
			'name' => $this->name,
			'category' => $this->category,
			'iabVendorId' => $this->iabVendorId,
			'iabPurposeIds' => $this->iabPurposeIds,
			'domains' => $this->domains,
			'scriptPatterns' => $this->scriptPatterns,
			'embedPatterns' => $this->embedPatterns,
			'cookies' => $this->cookies,
			'storageKeys' => $this->storageKeys,
			'privacyPolicyUrl' => $this->privacyPolicyUrl,
			'blockingMode' => $this->blockingMode,
			'enabled' => $this->enabled,
			'source' => $this->source,
		];
	}
}
