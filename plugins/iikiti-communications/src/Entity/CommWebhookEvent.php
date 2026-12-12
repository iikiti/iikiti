<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'comm_webhook_events')]
#[ORM\UniqueConstraint(name: 'uniq_comm_webhook_events_transport_provider', columns: ['transport_id', 'provider_event_id'])]
#[ORM\Index(name: 'idx_comm_webhook_events_received', columns: ['received_at'])]
class CommWebhookEvent
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'transport_id', type: Types::BIGINT)]
	private int $transportId;

	#[ORM\Column(name: 'provider_event_id', type: Types::STRING, length: 255)]
	private string $providerEventId;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 24)]
	private string $status = 'accepted';

	#[ORM\Column(name: 'received_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $receivedAt;

	public function __construct(int $transportId, string $providerEventId)
	{
		$this->transportId = $transportId;
		$this->providerEventId = $providerEventId;
		$this->receivedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getTransportId(): int
	{
		return $this->transportId;
	}

	public function getProviderEventId(): string
	{
		return $this->providerEventId;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): static
	{
		$this->status = $status;

		return $this;
	}
}
