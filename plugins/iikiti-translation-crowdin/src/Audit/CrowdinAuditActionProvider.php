<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationCrowdin\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class CrowdinAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'translation_crowdin_sync',
			'translation_crowdin_webhook',
		];
	}
}
