<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class TranslationAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'translation_drift_scan',
			'translation_ai_draft',
			'translation_xliff_export',
			'translation_xliff_import',
			'translation_tm_upsert',
			'translation_glossary_update',
			'translation_connector_sync',
		];
	}
}
