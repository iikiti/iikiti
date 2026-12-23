<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class GeoRoutingAuditActionProvider implements AuditActionProviderInterface
{
	public const string ACTION_RULE_CREATED = 'geo_rule_created';
	public const string ACTION_RULE_UPDATED = 'geo_rule_updated';
	public const string ACTION_RULE_DELETED = 'geo_rule_deleted';
	public const string ACTION_SETTINGS_UPDATED = 'geo_settings_updated';
	public const string ACTION_APP_SETTINGS_UPDATED = 'geo_app_settings_updated';

	#[\Override]
	public function getAuditActions(): array
	{
		return [
			self::ACTION_RULE_CREATED,
			self::ACTION_RULE_UPDATED,
			self::ACTION_RULE_DELETED,
			self::ACTION_SETTINGS_UPDATED,
			self::ACTION_APP_SETTINGS_UPDATED,
		];
	}
}
