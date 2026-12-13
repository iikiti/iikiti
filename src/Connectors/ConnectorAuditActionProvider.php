<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ConnectorAuditActionProvider implements AuditActionProviderInterface
{
	public const BINDING_CREATED = 'connector_binding_created';
	public const BINDING_UPDATED = 'connector_binding_updated';
	public const BINDING_DELETED = 'connector_binding_deleted';
	public const SYNC_COMPLETED = 'connector_sync_completed';
	public const SYNC_FAILED = 'connector_sync_failed';
	public const WEBHOOK_REJECTED = 'connector_webhook_rejected';

	#[\Override]
	public function getAuditActions(): array
	{
		return [
			self::BINDING_CREATED,
			self::BINDING_UPDATED,
			self::BINDING_DELETED,
			self::SYNC_COMPLETED,
			self::SYNC_FAILED,
			self::WEBHOOK_REJECTED,
		];
	}
}
