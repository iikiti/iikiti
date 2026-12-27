<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Directory\Repository\DirectoryOwnerEditTokenRepository;

#[ORM\Entity(repositoryClass: DirectoryOwnerEditTokenRepository::class)]
#[ORM\Table(name: 'directory_owner_edit_tokens')]
#[ORM\UniqueConstraint(name: 'uniq_directory_owner_edit_token_id', columns: ['token_id'])]
class DirectoryOwnerEditToken
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'token_id', type: Types::STRING, length: 32, options: ['fixed' => true])]
	private string $tokenId;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'entry_id', type: Types::BIGINT)]
	private int $entryId;

	#[ORM\Column(name: 'profile_id', type: Types::BIGINT)]
	private int $profileId;

	#[ORM\Column(name: 'state_salt', type: Types::STRING, length: 32, options: ['fixed' => true])]
	private string $stateSalt;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'use_count', type: Types::INTEGER)]
	private int $useCount = 0;

	#[ORM\Column(name: 'max_uses', type: Types::INTEGER, nullable: true)]
	private ?int $maxUses = null;

	#[ORM\Column(name: 'last_used_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastUsedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		string $tokenId,
		int $siteId,
		int $entryId,
		int $profileId,
		string $stateSalt,
		\DateTimeImmutable $expiresAt,
		?int $maxUses = null,
	) {
		$this->tokenId = $tokenId;
		$this->siteId = $siteId;
		$this->entryId = $entryId;
		$this->profileId = $profileId;
		$this->stateSalt = $stateSalt;
		$this->expiresAt = $expiresAt;
		$this->maxUses = null !== $maxUses && $maxUses > 0 ? $maxUses : null;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getTokenId(): string
	{
		return $this->tokenId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getEntryId(): int
	{
		return $this->entryId;
	}

	public function getProfileId(): int
	{
		return $this->profileId;
	}

	public function getStateSalt(): string
	{
		return $this->stateSalt;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function revoke(): self
	{
		$this->revokedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}

	public function isRevoked(): bool
	{
		return null !== $this->revokedAt;
	}

	public function getUseCount(): int
	{
		return $this->useCount;
	}

	public function getMaxUses(): ?int
	{
		return $this->maxUses;
	}

	public function getLastUsedAt(): ?\DateTimeImmutable
	{
		return $this->lastUsedAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'tokenIdPrefix' => substr($this->tokenId, 0, 8).'…',
			'siteId' => $this->siteId,
			'entryId' => $this->entryId,
			'profileId' => $this->profileId,
			'expiresAt' => $this->expiresAt->format(\DateTimeInterface::ATOM),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
			'useCount' => $this->useCount,
			'maxUses' => $this->maxUses,
			'lastUsedAt' => $this->lastUsedAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
