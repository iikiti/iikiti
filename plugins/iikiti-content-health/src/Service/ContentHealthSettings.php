<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use iikiti\CMS\Entity\Object\Site;

final readonly class ContentHealthSettings
{
	public const PLUGIN_SLUG = 'iikiti-content-health';
	public const NAMESPACE = 'plugin.iikiti-content-health';

	public function __construct()
	{
	}

	/**
	 * @return array{
	 *     wcag_mode: string,
	 *     link_scanner_enabled: bool,
	 *     scan_interval_hours: int,
	 *     external_link_scanning_enabled: bool,
	 *     max_external_urls_per_scan: int,
	 *     excluded_external_domains: list<string>,
	 *     transient_failure_threshold: int,
	 *     default_review_cadence_days: int,
	 *     default_review_assignee_role: string,
	 *     reset_cadence_on_publish: bool,
	 *     update_requested_cooldown_days: int,
	 *     not_found_monitor_enabled: bool,
	 *     not_found_max_entries: int,
	 *     not_found_retention_days: int,
	 *     not_found_rate_limit_per_ip_per_min: int,
	 *     not_found_site_surge_limit_per_min: int,
	 *     drift_enabled: bool,
	 *     drift_max_pages: int,
	 *     drift_csp_window_days: int,
	 *     drift_csp_min_hits: int,
	 *     drift_csp_max_new_per_scan: int,
	 *     drift_headless_enabled: bool,
	 *     brand_lint_mode: string,
	 *     brand_lint_pii_enabled: bool,
	 *     brand_lint_pii_flag_emails: bool,
	 *     brand_lint_pii_flag_phones: bool,
	 *     brand_lint_allow_pii_override: bool,
	 *     brand_lint_ai_tone_enabled: bool,
	 *     brand_lint_override_ttl_hours: int,
	 * }
	 */
	public function forSite(?Site $site): array
	{
		$raw = [];
		if ($site instanceof Site) {
			$raw = (array) $site->getConfiguration()->getPluginConfiguration(self::PLUGIN_SLUG);
		}

		$wcagMode = is_string($raw['wcagMode'] ?? null) ? strtolower(trim($raw['wcagMode'])) : 'advisory';
		if (!in_array($wcagMode, ['advisory', 'strict', 'off'], true)) {
			$wcagMode = 'advisory';
		}

		$brandLintMode = is_string($raw['brandLintMode'] ?? null) ? strtolower(trim($raw['brandLintMode'])) : 'advisory';
		if (!in_array($brandLintMode, ['advisory', 'strict', 'off'], true)) {
			$brandLintMode = 'advisory';
		}

		$excludedRaw = $raw['excludedExternalDomains'] ?? [];
		$excludedDomains = [];
		if (is_array($excludedRaw)) {
			foreach ($excludedRaw as $d) {
				if (is_string($d) && '' !== trim($d)) {
					$excludedDomains[] = strtolower(trim($d));
				}
			}
		}

		$roleKey = is_string($raw['defaultReviewAssigneeRole'] ?? null) && '' !== trim($raw['defaultReviewAssigneeRole']) ?
			strtoupper(trim($raw['defaultReviewAssigneeRole'])) :
			'ROLE_EDITOR';

		return [
			'wcag_mode' => $wcagMode,
			'link_scanner_enabled' => (bool) ($raw['linkScannerEnabled'] ?? false),
			'scan_interval_hours' => max(1, min(720, (int) ($raw['scanIntervalHours'] ?? 24))),
			'external_link_scanning_enabled' => (bool) ($raw['externalLinkScanningEnabled'] ?? true),
			'max_external_urls_per_scan' => max(10, min(5000, (int) ($raw['maxExternalUrlsPerScan'] ?? 500))),
			'excluded_external_domains' => $excludedDomains,
			'transient_failure_threshold' => max(1, min(10, (int) ($raw['transientFailureThreshold'] ?? 2))),
			'default_review_cadence_days' => max(0, min(3650, (int) ($raw['defaultReviewCadenceDays'] ?? 0))),
			'default_review_assignee_role' => $roleKey,
			'reset_cadence_on_publish' => (bool) ($raw['resetCadenceOnPublish'] ?? true),
			'update_requested_cooldown_days' => max(1, min(365, (int) ($raw['updateRequestedCooldownDays'] ?? 14))),
			'not_found_monitor_enabled' => (bool) ($raw['notFoundMonitorEnabled'] ?? true),
			'not_found_max_entries' => max(50, min(5000, (int) ($raw['notFoundMaxEntries'] ?? 500))),
			'not_found_retention_days' => max(1, min(365, (int) ($raw['notFoundRetentionDays'] ?? 30))),
			'not_found_rate_limit_per_ip_per_min' => max(1, min(60, (int) ($raw['notFoundRateLimitPerIpPerMin'] ?? 5))),
			'not_found_site_surge_limit_per_min' => max(5, min(500, (int) ($raw['notFoundSiteSurgeLimitPerMin'] ?? 30))),
			'drift_enabled' => (bool) ($raw['driftEnabled'] ?? false),
			'drift_max_pages' => max(5, min(500, (int) ($raw['driftMaxPages'] ?? 100))),
			'drift_csp_window_days' => max(1, min(90, (int) ($raw['driftCspWindowDays'] ?? 7))),
			'drift_csp_min_hits' => max(1, min(1000, (int) ($raw['driftCspMinHits'] ?? 3))),
			'drift_csp_max_new_per_scan' => max(1, min(200, (int) ($raw['driftCspMaxNewPerScan'] ?? 50))),
			'drift_headless_enabled' => (bool) ($raw['driftHeadlessEnabled'] ?? false),
			'brand_lint_mode' => $brandLintMode,
			'brand_lint_pii_enabled' => (bool) ($raw['brandLintPiiEnabled'] ?? true),
			'brand_lint_pii_flag_emails' => (bool) ($raw['brandLintPiiFlagEmails'] ?? false),
			'brand_lint_pii_flag_phones' => (bool) ($raw['brandLintPiiFlagPhones'] ?? false),
			'brand_lint_allow_pii_override' => (bool) ($raw['brandLintAllowPiiOverride'] ?? false),
			'brand_lint_ai_tone_enabled' => (bool) ($raw['brandLintAiToneEnabled'] ?? true),
			'brand_lint_override_ttl_hours' => max(1, min(168, (int) ($raw['brandLintOverrideTtlHours'] ?? 24))),
		];
	}
}
