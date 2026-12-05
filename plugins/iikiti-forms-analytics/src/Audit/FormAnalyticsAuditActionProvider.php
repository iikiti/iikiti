<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsAnalytics\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class FormAnalyticsAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'form_analytics_rule_created',
			'form_analytics_rule_deleted',
		];
	}
}
