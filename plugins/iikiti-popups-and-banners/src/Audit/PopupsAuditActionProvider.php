<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class PopupsAuditActionProvider implements AuditActionProviderInterface
{
	public const string ACTION_CREATED = 'popup_campaign_created';
	public const string ACTION_UPDATED = 'popup_campaign_updated';
	public const string ACTION_PUBLISHED = 'popup_campaign_published';
	public const string ACTION_UNPUBLISHED = 'popup_campaign_unpublished';
	public const string ACTION_DELETED = 'popup_campaign_deleted';
	public const string ACTION_PIPELINE_SYNCED = 'popup_pipeline_synced';

	#[\Override]
	public function getAuditActions(): array
	{
		return [
			self::ACTION_CREATED,
			self::ACTION_UPDATED,
			self::ACTION_PUBLISHED,
			self::ACTION_UNPUBLISHED,
			self::ACTION_DELETED,
			self::ACTION_PIPELINE_SYNCED,
		];
	}
}
