<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use Symfony\Component\HttpFoundation\Response;

final readonly class InboundWebhookVerificationResult
{
	public function __construct(
		public bool $valid,
		public ?string $idempotencyKey = null,
		public ?string $eventKey = null,
		public ?Response $immediateResponse = null,
		public ?string $error = null,
	) {
	}

	public static function invalid(string $error = 'Invalid webhook signature.'): self
	{
		return new self(valid: false, error: $error);
	}

	public static function handshake(Response $response): self
	{
		return new self(valid: true, immediateResponse: $response);
	}

	public static function accepted(string $idempotencyKey, string $eventKey = 'webhook'): self
	{
		return new self(valid: true, idempotencyKey: $idempotencyKey, eventKey: $eventKey);
	}
}
