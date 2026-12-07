<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_tax_exemptions')]
#[ORM\Index(name: 'idx_ecom_tax_exemption_site', columns: ['site_id', 'user_id', 'user_group_id'])]
class TaxExemption
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId = null;

	#[ORM\Column(name: 'user_group_id', type: Types::BIGINT, nullable: true)]
	private ?int $userGroupId = null;

	#[ORM\Column(name: 'country_code', type: Types::STRING, length: 2, nullable: true)]
	private ?string $countryCode = null;

	#[ORM\Column(name: 'region_code', type: Types::STRING, length: 32, nullable: true)]
	private ?string $regionCode = null;

	#[ORM\Column(name: 'certificate_ref', type: Types::STRING, length: 191, nullable: true)]
	private ?string $certificateRef = null;

	#[ORM\Column(name: 'verified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $verifiedAt = null;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	public function __construct(
		int $siteId,
		?int $userId = null,
		?int $userGroupId = null,
		?string $countryCode = null,
		?string $regionCode = null,
		?string $certificateRef = null,
		?\DateTimeImmutable $verifiedAt = null,
		?\DateTimeImmutable $expiresAt = null,
	) {
		$this->siteId = $siteId;
		$this->userId = $userId;
		$this->userGroupId = $userGroupId;
		$this->countryCode = null !== $countryCode && '' !== trim($countryCode) ? strtoupper(substr(trim($countryCode), 0, 2)) : null;
		$this->regionCode = null !== $regionCode && '' !== trim($regionCode) ? strtoupper(substr(trim($regionCode), 0, 32)) : null;
		$this->certificateRef = null !== $certificateRef ? substr(trim($certificateRef), 0, 191) : null;
		$this->verifiedAt = $verifiedAt;
		$this->expiresAt = $expiresAt;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getUserGroupId(): ?int
	{
		return $this->userGroupId;
	}

	public function getCountryCode(): ?string
	{
		return $this->countryCode;
	}

	public function getRegionCode(): ?string
	{
		return $this->regionCode;
	}

	public function getCertificateRef(): ?string
	{
		return $this->certificateRef;
	}

	public function getVerifiedAt(): ?\DateTimeImmutable
	{
		return $this->verifiedAt;
	}

	public function getExpiresAt(): ?\DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function isValidAt(\DateTimeImmutable $now): bool
	{
		if (null === $this->verifiedAt) {
			return false;
		}
		if (null !== $this->expiresAt && $now > $this->expiresAt) {
			return false;
		}

		return true;
	}
}
