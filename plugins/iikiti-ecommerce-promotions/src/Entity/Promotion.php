<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_promotions')]
class Promotion
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'name', type: Types::STRING, length: 191)]
	private string $name;

	#[ORM\Column(name: 'priority', type: Types::INTEGER)]
	private int $priority = 0;

	#[ORM\Column(name: 'exclusive', type: Types::BOOLEAN)]
	private bool $exclusive = false;

	#[ORM\Column(name: 'enabled', type: Types::BOOLEAN)]
	private bool $enabled = true;

	/** @var list<array<string, mixed>> */
	#[ORM\Column(name: 'rules_json', type: Types::JSON)]
	private array $rulesJson = [];

	/** @var list<array<string, mixed>> */
	#[ORM\Column(name: 'actions_json', type: Types::JSON)]
	private array $actionsJson = [];

	#[ORM\Column(name: 'starts_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $startsAt = null;

	#[ORM\Column(name: 'ends_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $endsAt = null;

	public function __construct(int $siteId, string $name, int $priority = 0, bool $exclusive = false)
	{
		$this->siteId = $siteId;
		$this->name = substr(trim($name), 0, 191);
		$this->priority = $priority;
		$this->exclusive = $exclusive;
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

	public function getPriority(): int
	{
		return $this->priority;
	}

	public function setPriority(int $priority): self
	{
		$this->priority = $priority;

		return $this;
	}

	public function isExclusive(): bool
	{
		return $this->exclusive;
	}

	public function setExclusive(bool $exclusive): self
	{
		$this->exclusive = $exclusive;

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

	/** @return list<array<string, mixed>> */
	public function getRulesJson(): array
	{
		return $this->rulesJson;
	}

	/** @param list<array<string, mixed>> $rules */
	public function setRulesJson(array $rules): self
	{
		$this->rulesJson = $rules;

		return $this;
	}

	/** @return list<array<string, mixed>> */
	public function getActionsJson(): array
	{
		return $this->actionsJson;
	}

	/** @param list<array<string, mixed>> $actions */
	public function setActionsJson(array $actions): self
	{
		$this->actionsJson = $actions;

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
}
