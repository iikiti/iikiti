<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class ExperimentsAuditActionProvider implements AuditActionProviderInterface
{
	public const string ACTION_CREATED = 'experiment_created';
	public const string ACTION_UPDATED = 'experiment_updated';
	public const string ACTION_STATUS_CHANGED = 'experiment_status_changed';
	public const string ACTION_WINNER_PROMOTED = 'experiment_winner_promoted';
	public const string ACTION_DELETED = 'experiment_deleted';

	#[\Override]
	public function getAuditActions(): array
	{
		return [
			self::ACTION_CREATED,
			self::ACTION_UPDATED,
			self::ACTION_STATUS_CHANGED,
			self::ACTION_WINNER_PROMOTED,
			self::ACTION_DELETED,
		];
	}
}
