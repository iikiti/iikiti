<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class AiAuthoringAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ai_authoring_generated',
			'ai_authoring_applied',
			'ai_translation_draft',
		];
	}
}
