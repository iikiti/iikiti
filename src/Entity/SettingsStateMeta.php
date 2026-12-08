<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\SettingsStateMetaRepository;

#[ORM\Entity(repositoryClass: SettingsStateMetaRepository::class)]
#[ORM\Table(name: 'settings_state_meta')]
class SettingsStateMeta
{
	#[ORM\Id]
	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $scope;

	#[ORM\Id]
	#[ORM\Column(name: 'target_id', type: Types::BIGINT)]
	private int $targetId;

	#[ORM\Id]
	#[ORM\Column(type: Types::STRING, length: 128)]
	private string $namespace;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId = 0;

	#[ORM\Column(type: Types::INTEGER)]
	private int $version = 1;

	#[ORM\Column(name: 'content_epoch', type: Types::INTEGER)]
	private int $contentEpoch = 0;

	#[ORM\Column(name: 'editing_mode', type: Types::STRING, length: 16)]
	private string $editingMode = 'inherit';

	#[ORM\Column(name: 'last_captured_hash', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $lastCapturedHash = null;

	#[ORM\Column(name: 'last_saved_by', type: Types::BIGINT, nullable: true)]
	private ?int $lastSavedBy = null;

	#[ORM\Column(name: 'last_saved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastSavedAt = null;

	public function __construct(string $scope, int $targetId, string $namespace, int $siteId = 0)
	{
		$this->scope = $scope;
		$this->targetId = $targetId;
		$this->namespace = $namespace;
		$this->siteId = $siteId;
	}

	public function getScope(): string
	{
		return $this->scope;
	}

	public function getTargetId(): int
	{
		return $this->targetId;
	}

	public function getNamespace(): string
	{
		return $this->namespace;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getVersion(): int
	{
		return $this->version;
	}

	public function incrementVersion(): self
	{
		++$this->version;

		return $this;
	}

	public function getContentEpoch(): int
	{
		return $this->contentEpoch;
	}

	public function incrementContentEpoch(): self
	{
		++$this->contentEpoch;

		return $this;
	}

	public function getEditingMode(): string
	{
		return $this->editingMode;
	}

	public function setEditingMode(string $editingMode): self
	{
		$this->editingMode = in_array($editingMode, ['inherit', 'collaborative', 'exclusive'], true) ? $editingMode : 'inherit';

		return $this;
	}

	public function getLastCapturedHash(): ?string
	{
		return $this->lastCapturedHash;
	}

	public function setLastCapturedHash(?string $hash): self
	{
		$this->lastCapturedHash = $hash;

		return $this;
	}

	public function getLastSavedBy(): ?int
	{
		return $this->lastSavedBy;
	}

	public function setLastSavedBy(?int $userId): self
	{
		$this->lastSavedBy = $userId;

		return $this;
	}

	public function getLastSavedAt(): ?\DateTimeImmutable
	{
		return $this->lastSavedAt;
	}

	public function setLastSavedAt(?\DateTimeImmutable $savedAt): self
	{
		$this->lastSavedAt = $savedAt;

		return $this;
	}

	public function computeEtag(): string
	{
		return sprintf('W/"settings-%s-%d-%s-v%d-e%d"', $this->scope, $this->targetId, $this->namespace, $this->version, $this->contentEpoch);
	}
}
