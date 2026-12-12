<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_message_events')]
#[ORM\Index(name: 'idx_comm_message_events_message', columns: ['message_id'])]
#[ORM\Index(name: 'idx_comm_message_events_site_type_time', columns: ['site_id', 'type', 'occurred_at'])]
class CommMessageEvent
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, nullable: true)]
	private ?int $siteId = null;

	#[ORM\Column(name: 'message_id', type: Types::BIGINT, nullable: true)]
	private ?int $messageId = null;

	#[ORM\Column(name: 'transport_id', type: Types::BIGINT, nullable: true)]
	private ?int $transportId = null;

	#[ORM\Column(name: 'type', type: Types::STRING, length: 32)]
	private string $type;

	#[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $occurredAt;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'meta', type: Types::JSON, nullable: true)]
	private ?array $meta = null;

	/**
	 * @param array<string, mixed>|null $meta
	 */
	public function __construct(
		string $type,
		?int $siteId = null,
		?int $messageId = null,
		?int $transportId = null,
		?\DateTimeImmutable $occurredAt = null,
		?array $meta = null,
	) {
		$this->type = $type;
		$this->siteId = $siteId;
		$this->messageId = $messageId;
		$this->transportId = $transportId;
		$this->occurredAt = $occurredAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->meta = $meta;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getType(): string
	{
		return $this->type;
	}
}
