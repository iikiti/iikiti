<?php

declare(strict_types=1);

namespace iikiti\Extension\StorageS3\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class StorageS3AuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'storage_s3_migrated',
		];
	}
}
