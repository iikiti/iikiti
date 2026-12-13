<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class HubSpotAuditActionProvider implements AuditActionProviderInterface
{
	public const CONTACT_SYNCED = 'hubspot_contact_synced';
	public const INBOUND_APPLIED = 'hubspot_inbound_applied';

	#[\Override]
	public function getAuditActions(): array
	{
		return [self::CONTACT_SYNCED, self::INBOUND_APPLIED];
	}
}
