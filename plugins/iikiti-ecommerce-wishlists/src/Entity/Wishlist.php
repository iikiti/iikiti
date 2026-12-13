<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceWishlists\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_wishlists')]
#[ORM\Index(name: 'idx_ecom_wl_site_user', columns: ['site_id', 'user_id'])]
#[ORM\Index(name: 'idx_ecom_wl_site_guest', columns: ['site_id', 'guest_token_hash'])]
class Wishlist
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT, nullable: true)]
	private ?int $userId;

	#[ORM\Column(name: 'guest_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $guestTokenHash;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'share_token_hash', type: Types::STRING, length: 64, nullable: true, unique: true)]
	private ?string $shareTokenHash = null;

	#[ORM\Column(name: 'is_public', type: Types::BOOLEAN)]
	private bool $isPublic = false;

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $name = 'Wishlist', ?int $userId = null, ?string $guestTokenHash = null)
	{
		$this->siteId = $siteId;
		$trimmed = trim($name);
		$this->name = substr('' !== $trimmed ? $trimmed : 'Wishlist', 0, 120);
		$this->userId = $userId;
		$this->guestTokenHash = $guestTokenHash;
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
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

	public function isPublic(): bool
	{
		return $this->isPublic;
	}

	public function enableSharing(string $shareTokenHash): self
	{
		$this->shareTokenHash = $shareTokenHash;
		$this->isPublic = true;
		$this->updatedAt = new \DateTimeImmutable();

		return $this;
	}
}
