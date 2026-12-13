<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\Event;

/**
 * Dispatched when an inbound CRM webhook or polling sync validates and accepts
 * an allowlisted, non-privileged field update for a linked local entity.
 */
final readonly class ConnectorInboundRecordSyncedEvent
{
	/**
	 * @param array<string,string> $allowedFields
	 */
	public function __construct(
		public int $siteId,
		public string $connectorKey,
		public string $localEntityType,
		public string $localEntityId,
		public string $externalEntityId,
		public array $allowedFields,
	) {
	}
}
