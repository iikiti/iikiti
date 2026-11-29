<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;

/**
 * Derived inverted "Where Used" index mapping a {@see Object\ReusableBlock}
 * (synced component) to every template, page, shell, or reusable block tree
 * that references it. Rebuilt automatically on save and via CLI.
 */
#[ORM\Entity(repositoryClass: ReusableBlockUsageRepository::class)]
#[ORM\Table(name: 'reusable_block_usages')]
#[ORM\Index(name: 'idx_reusable_block_usages_block', columns: ['reusable_block_id', 'is_draft'])]
#[ORM\Index(name: 'idx_reusable_block_usages_context', columns: ['context_type', 'context_id', 'is_draft'])]
class ReusableBlockUsage
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'reusable_block_id', type: Types::BIGINT)]
	private int|string $reusableBlockId;

	#[ORM\Column(name: 'context_type', type: Types::STRING, length: 32)]
	private string $contextType;

	#[ORM\Column(name: 'context_id', type: Types::BIGINT)]
	private int|string $contextId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['default' => 0])]
	private int|string $siteId = 0;

	#[ORM\Column(name: 'is_draft', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $isDraft = false;

	#[ORM\Column(name: 'block_path', type: Types::STRING, length: 255)]
	private string $blockPath;

	public function __construct(
		int|string $reusableBlockId,
		string $contextType,
		int|string $contextId,
		int|string $siteId = 0,
		bool $isDraft = false,
		string $blockPath = '',
	) {
		$this->reusableBlockId = $reusableBlockId;
		$this->contextType = strtolower(trim($contextType));
		$this->contextId = $contextId;
		$this->siteId = $siteId;
		$this->isDraft = $isDraft;
		$this->blockPath = mb_substr(trim($blockPath), 0, 255);
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getReusableBlockId(): int|string
	{
		return $this->reusableBlockId;
	}

	public function getContextType(): string
	{
		return $this->contextType;
	}

	public function getContextId(): int|string
	{
		return $this->contextId;
	}

	public function getSiteId(): int|string
	{
		return $this->siteId;
	}

	public function isDraft(): bool
	{
		return $this->isDraft;
	}

	public function getBlockPath(): string
	{
		return $this->blockPath;
	}
}
