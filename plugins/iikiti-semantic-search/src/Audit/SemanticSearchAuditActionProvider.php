<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class SemanticSearchAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'semantic_backfill_triggered',
			'semantic_embeddings_pruned',
		];
	}
}
