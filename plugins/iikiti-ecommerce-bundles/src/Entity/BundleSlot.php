<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_bundle_slots')]
#[ORM\Index(name: 'idx_ecom_bundle_slot_bundle', columns: ['bundle_id', 'position'])]
class BundleSlot
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'bundle_id', type: Types::BIGINT)]
	private int $bundleId;

	#[ORM\Column(name: 'title', type: Types::STRING, length: 191)]
	private string $title;

	#[ORM\Column(name: 'position', type: Types::INTEGER)]
	private int $position = 0;

	#[ORM\Column(name: 'min_select', type: Types::INTEGER)]
	private int $minSelect = 1;

	#[ORM\Column(name: 'max_select', type: Types::INTEGER)]
	private int $maxSelect = 1;

	#[ORM\Column(name: 'required', type: Types::BOOLEAN)]
	private bool $required = true;

	public function __construct(
		int $siteId,
		int $bundleId,
		string $title,
		int $position = 0,
		int $minSelect = 1,
		int $maxSelect = 1,
		bool $required = true,
	) {
		$this->siteId = $siteId;
		$this->bundleId = $bundleId;
		$this->title = mb_substr(trim($title), 0, 191);
		$this->position = max(0, $position);
		$this->minSelect = max(0, $minSelect);
		$this->maxSelect = max(max(1, $this->minSelect), $maxSelect);
		$this->required = $required;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getBundleId(): int
	{
		return $this->bundleId;
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function setTitle(string $title): self
	{
		$this->title = mb_substr(trim($title), 0, 191);

		return $this;
	}

	public function getPosition(): int
	{
		return $this->position;
	}

	public function setPosition(int $position): self
	{
		$this->position = max(0, $position);

		return $this;
	}

	public function getMinSelect(): int
	{
		return $this->minSelect;
	}

	public function setMinSelect(int $minSelect): self
	{
		$this->minSelect = max(0, $minSelect);

		return $this;
	}

	public function getMaxSelect(): int
	{
		return $this->maxSelect;
	}

	public function setMaxSelect(int $maxSelect): self
	{
		$this->maxSelect = max(1, $maxSelect);

		return $this;
	}

	public function isRequired(): bool
	{
		return $this->required;
	}

	public function setRequired(bool $required): self
	{
		$this->required = $required;

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'bundleId' => $this->bundleId,
			'title' => $this->title,
			'position' => $this->position,
			'minSelect' => $this->minSelect,
			'maxSelect' => $this->maxSelect,
			'required' => $this->required,
		];
	}
}
