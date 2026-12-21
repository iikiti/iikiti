<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_price_lists')]
class PriceList
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'user_group_id', type: Types::BIGINT, nullable: true)]
	private ?int $userGroupId = null;

	#[ORM\Column(name: 'account_type_id', type: Types::BIGINT, nullable: true)]
	private ?int $accountTypeId = null;

	#[ORM\Column(name: 'currency_code', type: Types::STRING, length: 3)]
	private string $currencyCode = 'USD';

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 0;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'starts_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startsAt = null;

	#[ORM\Column(name: 'ends_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endsAt = null;

	public function __construct(int $siteId, string $name, string $currencyCode = 'USD', ?int $userGroupId = null, int $priority = 0)
	{
		$this->siteId = $siteId;
		$this->name = substr(trim($name), 0, 191);
		$this->currencyCode = strtoupper(trim($currencyCode));
		$this->userGroupId = $userGroupId;
		$this->priority = $priority;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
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

	public function getUserGroupId(): ?int
	{
		return $this->userGroupId;
	}

	public function setUserGroupId(?int $userGroupId): self
	{
		$this->userGroupId = $userGroupId;

		return $this;
	}

	public function getAccountTypeId(): ?int
	{
		return $this->accountTypeId;
	}

	public function setAccountTypeId(?int $accountTypeId): self
	{
		$this->accountTypeId = null !== $accountTypeId && $accountTypeId > 0 ? $accountTypeId : null;

		return $this;
	}

	public function getCurrencyCode(): string
	{
		return $this->currencyCode;
	}

	public function setCurrencyCode(string $currencyCode): self
	{
		$this->currencyCode = strtoupper(trim($currencyCode));

		return $this;
	}

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = $priority;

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

	public function getStartsAt(): ?\DateTimeImmutable
	{
		return $this->startsAt;
	}

	public function setStartsAt(?\DateTimeImmutable $startsAt): self
	{
		$this->startsAt = $startsAt;

		return $this;
	}

	public function getEndsAt(): ?\DateTimeImmutable
	{
		return $this->endsAt;
	}

	public function setEndsAt(?\DateTimeImmutable $endsAt): self
	{
		$this->endsAt = $endsAt;

		return $this;
	}

	public function isActiveAt(\DateTimeImmutable $now): bool
	{
		if (!$this->enabled) {
			return false;
		}
		if (null !== $this->startsAt && $now < $this->startsAt) {
			return false;
		}
		if (null !== $this->endsAt && $now > $this->endsAt) {
			return false;
		}

		return true;
	}
}
