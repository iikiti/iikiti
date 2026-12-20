<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class FontsAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'font_uploaded',
			'font_updated',
			'font_deleted',
			'font_reprocessed',
		];
	}
}
