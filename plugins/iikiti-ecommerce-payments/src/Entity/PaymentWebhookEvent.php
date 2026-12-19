<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_payment_webhook_events')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_webhook_site_gateway_event', columns: ['site_id', 'gateway_code', 'external_event_id'])]
class PaymentWebhookEvent
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'gateway_code', type: Types::STRING, length: 64)]
	private string $gatewayCode;

	#[ORM\Column(name: 'external_event_id', type: Types::STRING, length: 191)]
	private string $externalEventId;

	#[ORM\Column(name: 'event_type', type: Types::STRING, length: 128)]
	private string $eventType;

	#[ORM\Column(name: 'status', type: Types::STRING, length: 32)]
	private string $status = 'received';

	#[ORM\Column(name: 'received_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $receivedAt;

	#[ORM\Column(name: 'processed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $processedAt = null;

	/** @var array<string, scalar|null>|null */
	#[ORM\Column(name: 'summary_json', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $summaryJson = null;

	public function __construct(int $siteId, string $gatewayCode, string $externalEventId, string $eventType)
	{
		$this->siteId = $siteId;
		$this->gatewayCode = substr(trim($gatewayCode), 0, 64);
		$this->externalEventId = substr(trim($externalEventId), 0, 191);
		$this->eventType = substr(trim($eventType), 0, 128);
		$this->receivedAt = new \DateTimeImmutable();
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getGatewayCode(): string
	{
		return $this->gatewayCode;
	}

	public function getExternalEventId(): string
	{
		return $this->externalEventId;
	}

	public function getEventType(): string
	{
		return $this->eventType;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	/**
	 * @return array<string, scalar|null>
	 */
	public function getSummary(): array
	{
		return is_array($this->summaryJson) ? $this->summaryJson : [];
	}

	public function markProcessed(): self
	{
		$this->status = 'processed';
		$this->processedAt = new \DateTimeImmutable();

		return $this;
	}
}
