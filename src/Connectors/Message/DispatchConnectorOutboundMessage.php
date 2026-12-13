<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\Message;

final readonly class DispatchConnectorOutboundMessage
{
	/**
	 * @param array<string,mixed> $payload
	 */
	public function __construct(
		public int $bindingId,
		public int $siteId,
		public string $connectorKey,
		public string $eventKey,
		public string $idempotencyKey,
		public array $payload,
	) {
	}
}
