<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_b2b_rfq_messages')]
#[ORM\Index(name: 'idx_ecom_b2b_rfq_msg_rfq', columns: ['rfq_id', 'created_at'])]
class B2bRfqMessage
{
	public const string SIDE_BUYER = 'buyer';
	public const string SIDE_SELLER = 'seller';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'rfq_id', type: Types::BIGINT)]
	private int $rfqId;

	#[ORM\Column(name: 'author_user_id', type: Types::BIGINT)]
	private int $authorUserId;

	#[ORM\Column(name: 'author_side', type: Types::STRING, length: 16)]
	private string $authorSide;

	#[ORM\Column(name: 'body', type: Types::TEXT)]
	private string $body;

	#[ORM\Column(name: 'is_internal', type: Types::BOOLEAN)]
	private bool $isInternal = false;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(int $rfqId, int $authorUserId, string $authorSide, string $body, bool $isInternal = false)
	{
		if (!in_array($authorSide, [self::SIDE_BUYER, self::SIDE_SELLER], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid author_side "%s".', $authorSide));
		}
		$this->rfqId = $rfqId;
		$this->authorUserId = $authorUserId;
		$this->authorSide = $authorSide;
		$this->body = trim($body);
		$this->isInternal = self::SIDE_SELLER === $authorSide && $isInternal;
		$this->createdAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getRfqId(): int
	{
		return $this->rfqId;
	}

	public function getAuthorUserId(): int
	{
		return $this->authorUserId;
	}

	public function getAuthorSide(): string
	{
		return $this->authorSide;
	}

	public function getBody(): string
	{
		return $this->body;
	}

	public function isInternal(): bool
	{
		return $this->isInternal;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'authorUserId' => $this->authorUserId,
			'authorSide' => $this->authorSide,
			'body' => $this->body,
			'isInternal' => $this->isInternal,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
