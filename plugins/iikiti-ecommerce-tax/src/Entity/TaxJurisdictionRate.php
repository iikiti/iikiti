<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\EcommerceCore\Contract\TaxRateRecord;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_tax_jurisdiction_rates')]
#[ORM\Index(name: 'idx_ecom_tax_rate_lookup', columns: ['site_id', 'country_code', 'region_code', 'postal_prefix', 'tax_class_code'])]
class TaxJurisdictionRate
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'source_code', type: Types::STRING, length: 64)]
	private string $sourceCode = 'manual';

	#[ORM\Column(name: 'tax_class_code', type: Types::STRING, length: 64)]
	private string $taxClassCode = 'standard';

	#[ORM\Column(name: 'level', type: Types::STRING, length: 16)]
	private string $level;

	#[ORM\Column(name: 'country_code', type: Types::STRING, length: 2)]
	private string $countryCode;

	#[ORM\Column(name: 'region_code', type: Types::STRING, length: 32, nullable: true)]
	private ?string $regionCode = null;

	#[ORM\Column(name: 'postal_prefix', type: Types::STRING, length: 32, nullable: true)]
	private ?string $postalPrefix = null;

	#[ORM\Column(name: 'rate_ppm', type: Types::INTEGER)]
	private int $ratePpm;

	#[ORM\Column(name: 'is_compound', type: Types::BOOLEAN)]
	private bool $isCompound = false;

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 0;

	#[ORM\Column(name: 'effective_from', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $effectiveFrom = null;

	#[ORM\Column(name: 'effective_to', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $effectiveTo = null;

	#[ORM\Column(name: 'label', type: Types::STRING, length: 191)]
	private string $label;

	public function __construct(
		int $siteId,
		string $sourceCode,
		string $taxClassCode,
		string $level,
		string $countryCode,
		?string $regionCode,
		?string $postalPrefix,
		int $ratePpm,
		bool $isCompound,
		int $priority,
		string $label,
		?\DateTimeImmutable $effectiveFrom = null,
		?\DateTimeImmutable $effectiveTo = null,
	) {
		if (!in_array($level, [TaxRateRecord::LEVEL_NATIONAL, TaxRateRecord::LEVEL_REGIONAL, TaxRateRecord::LEVEL_LOCAL], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid tax level "%s".', $level));
		}
		if ($ratePpm < 0 || $ratePpm > 1000000) {
			throw new \InvalidArgumentException('rate_ppm must be between 0 and 1000000.');
		}
		$this->siteId = $siteId;
		$this->sourceCode = substr(trim($sourceCode), 0, 64);
		$this->taxClassCode = strtolower(substr(trim($taxClassCode), 0, 64));
		$this->level = $level;
		$this->countryCode = strtoupper(substr(trim($countryCode), 0, 2));
		$this->regionCode = null !== $regionCode && '' !== trim($regionCode) ? strtoupper(substr(trim($regionCode), 0, 32)) : null;
		$this->postalPrefix = null !== $postalPrefix && '' !== trim($postalPrefix) ?
			strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $postalPrefix), 0, 32)) :
			null;
		$this->ratePpm = $ratePpm;
		$this->isCompound = $isCompound;
		$this->priority = $priority;
		$this->label = substr(trim($label), 0, 191);
		$this->effectiveFrom = $effectiveFrom;
		$this->effectiveTo = $effectiveTo;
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

	public function getTaxClassCode(): string
	{
		return $this->taxClassCode;
	}

	public function getLevel(): string
	{
		return $this->level;
	}

	public function getCountryCode(): string
	{
		return $this->countryCode;
	}

	public function getRegionCode(): ?string
	{
		return $this->regionCode;
	}

	public function getPostalPrefix(): ?string
	{
		return $this->postalPrefix;
	}

	public function getRatePpm(): int
	{
		return $this->ratePpm;
	}

	public function isCompound(): bool
	{
		return $this->isCompound;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function getEffectiveFrom(): ?\DateTimeImmutable
	{
		return $this->effectiveFrom;
	}

	public function getEffectiveTo(): ?\DateTimeImmutable
	{
		return $this->effectiveTo;
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function isEffectiveAt(\DateTimeImmutable $now): bool
	{
		if (null !== $this->effectiveFrom && $now < $this->effectiveFrom) {
			return false;
		}
		if (null !== $this->effectiveTo && $now > $this->effectiveTo) {
			return false;
		}

		return true;
	}
}
