<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationDeepL\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class DeepLAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'translation_deepl_sync',
			'translation_deepl_glossary',
		];
	}
}
