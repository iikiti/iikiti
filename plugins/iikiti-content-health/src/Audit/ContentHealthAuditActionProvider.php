<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class ContentHealthAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'health_scan_run',
			'health_link_ignore',
			'health_link_resolve',
			'health_policy_update',
			'health_review_create',
			'health_review_complete',
			'health_wcag_override',
			'health_404_ignore',
			'health_404_resolve',
			'health_404_clear',
			'health_drift_scan',
			'health_drift_triage',
			'health_drift_allowlist',
			'health_style_guide_update',
			'health_glossary_update',
			'health_reg_rule_update',
			'health_brand_override',
			'health_ai_tone_check',
		];
	}
}
