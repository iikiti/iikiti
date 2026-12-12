<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class BusinessLocationsAuditActionProvider implements AuditActionProviderInterface
{
	public function getAuditActions(): array
	{
		return [
			'business_created',
			'business_updated',
			'business_deleted',
			'location_created',
			'location_updated',
			'location_deleted',
		];
	}
}
