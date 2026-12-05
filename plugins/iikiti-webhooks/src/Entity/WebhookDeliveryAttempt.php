<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryAttemptRepository;

#[ORM\Entity(repositoryClass: WebhookDeliveryAttemptRepository::class)]
#[ORM\Table(name: 'webhook_delivery_attempts')]
class WebhookDeliveryAttempt
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'delivery_id', type: Types::BIGINT)]
	private int $deliveryId;

	#[ORM\Column(name: 'attempt_number', type: Types::SMALLINT)]
	private int $attemptNumber;

	#[ORM\Column(name: 'request_url', type: Types::STRING, length: 2048)]
	private string $requestUrl;

	#[ORM\Column(name: 'http_status', type: Types::SMALLINT, nullable: true)]
	private ?int $httpStatus;

	#[ORM\Column(name: 'duration_ms', type: Types::INTEGER)]
	private int $durationMs;

	/** @var array<string,string>|null */
	#[ORM\Column(name: 'response_headers_excerpt', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $responseHeadersExcerpt;

	#[ORM\Column(name: 'response_body_excerpt', type: Types::TEXT, nullable: true)]
	private ?string $responseBodyExcerpt;

	#[ORM\Column(name: 'error_message', type: Types::STRING, length: 500, nullable: true)]
	private ?string $errorMessage;

	#[ORM\Column(name: 'attempted_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $attemptedAt;

	/**
	 * @param array<string,string>|null $responseHeadersExcerpt
	 */
	public function __construct(
		int $deliveryId,
		int $attemptNumber,
		string $requestUrl,
		?int $httpStatus,
		int $durationMs,
		?array $responseHeadersExcerpt = null,
		?string $responseBodyExcerpt = null,
		?string $errorMessage = null,
	) {
		$this->deliveryId = $deliveryId;
		$this->attemptNumber = $attemptNumber;
		$this->requestUrl = $requestUrl;
		$this->httpStatus = $httpStatus;
		$this->durationMs = max(0, $durationMs);
		$this->responseHeadersExcerpt = $responseHeadersExcerpt;
		$this->responseBodyExcerpt = $responseBodyExcerpt;
		$this->errorMessage = $errorMessage;
		$this->attemptedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getDeliveryId(): int
	{
		return $this->deliveryId;
	}

	public function getAttemptNumber(): int
	{
		return $this->attemptNumber;
	}

	public function getRequestUrl(): string
	{
		return $this->requestUrl;
	}

	public function getHttpStatus(): ?int
	{
		return $this->httpStatus;
	}

	public function getDurationMs(): int
	{
		return $this->durationMs;
	}

	/** @return array<string,string>|null */
	public function getResponseHeadersExcerpt(): ?array
	{
		return $this->responseHeadersExcerpt;
	}

	public function getResponseBodyExcerpt(): ?string
	{
		return $this->responseBodyExcerpt;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	public function getAttemptedAt(): \DateTimeImmutable
	{
		return $this->attemptedAt;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'deliveryId' => $this->getDeliveryId(),
			'attemptNumber' => $this->attemptNumber,
			'requestUrl' => $this->requestUrl,
			'httpStatus' => $this->httpStatus,
			'durationMs' => $this->durationMs,
			'responseHeadersExcerpt' => $this->responseHeadersExcerpt,
			'responseBodyExcerpt' => $this->responseBodyExcerpt,
			'errorMessage' => $this->errorMessage,
			'attemptedAt' => $this->attemptedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
