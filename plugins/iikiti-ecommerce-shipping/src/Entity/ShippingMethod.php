<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_shipping_methods')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_ship_method_site_code', columns: ['site_id', 'code'])]
#[ORM\Index(name: 'idx_ecom_ship_method_zone', columns: ['zone_id'])]
class ShippingMethod
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'zone_id', type: Types::BIGINT)]
	private int $zoneId;

	#[ORM\Column(name: 'code', type: Types::STRING, length: 64)]
	private string $code;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'calculator_type', type: Types::STRING, length: 64)]
	private string $calculatorType;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'config_json', type: Types::JSON)]
	private array $configJson = [];

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	/** @var list<int> */
	#[ORM\Column(name: 'allowed_user_group_ids', type: Types::JSON)]
	private array $allowedUserGroupIds = [];

	public function __construct(int $siteId, int $zoneId, string $code, string $name, string $calculatorType)
	{
		$this->siteId = $siteId;
		$this->zoneId = $zoneId;
		$this->code = substr(trim($code), 0, 64);
		$this->name = substr(trim($name), 0, 191);
		$this->calculatorType = substr(trim($calculatorType), 0, 64);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getZoneId(): int
	{
		return $this->zoneId;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): self
	{
		$this->name = substr(trim($name), 0, 191);

		return $this;
	}

	public function getCalculatorType(): string
	{
		return $this->calculatorType;
	}

	/** @return array<string, mixed> */
	public function getConfigJson(): array
	{
		return $this->configJson;
	}

	/** @param array<string, mixed> $config */
	public function setConfigJson(array $config): self
	{
		$this->configJson = $config;

		return $this;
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

	/** @return list<int> */
	public function getAllowedUserGroupIds(): array
	{
		return $this->allowedUserGroupIds;
	}

	/** @param list<int> $groupIds */
	public function setAllowedUserGroupIds(array $groupIds): self
	{
		$this->allowedUserGroupIds = array_values(array_unique(array_map('intval', $groupIds)));

		return $this;
	}
}
