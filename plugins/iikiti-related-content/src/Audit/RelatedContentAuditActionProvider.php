<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class RelatedContentAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'related_links_set',
			'related_rule_saved',
			'related_rule_deleted',
			'related_sugg_decided',
			'related_ai_suggest',
		];
	}
}
