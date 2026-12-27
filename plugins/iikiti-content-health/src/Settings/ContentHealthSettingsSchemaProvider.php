<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

final readonly class ContentHealthSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: ContentHealthSettings::NAMESPACE,
				label: 'Content Health',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'wcagMode', type: 'select', label: 'Pre-Publish WCAG 2.2 AA Mode', default: 'advisory', options: [
						['value' => 'advisory', 'label' => 'Advisory (warn before publishing)'],
						['value' => 'strict', 'label' => 'Strict (block publishing on AA errors)'],
						['value' => 'off', 'label' => 'Off'],
					], order: 10),
					new SettingsField(key: 'linkScannerEnabled', type: 'bool', label: 'Enable Scheduled Broken-Link Scanner', default: false, order: 20),
					new SettingsField(key: 'scanIntervalHours', type: 'int', label: 'Link Scan Interval (Hours)', default: 24, min: 1, max: 720, order: 25),
					new SettingsField(key: 'externalLinkScanningEnabled', type: 'bool', label: 'Check External Links (SSRF-Guarded)', default: true, order: 30),
					new SettingsField(key: 'maxExternalUrlsPerScan', type: 'int', label: 'Max External URLs per Scan', default: 500, min: 10, max: 5000, order: 35),
					new SettingsField(key: 'transientFailureThreshold', type: 'int', label: 'Transient Failure Threshold', default: 2, min: 1, max: 10, order: 40),
					new SettingsField(key: 'defaultReviewCadenceDays', type: 'int', label: 'Default Review Cadence (Days, 0 = Off)', default: 0, min: 0, max: 3650, order: 50),
					new SettingsField(key: 'defaultReviewAssigneeRole', type: 'string', label: 'Default Review Assignee Role', default: 'ROLE_EDITOR', order: 55),
					new SettingsField(key: 'resetCadenceOnPublish', type: 'bool', label: 'Reset Review Cadence on Publish', default: true, order: 60),
					new SettingsField(key: 'updateRequestedCooldownDays', type: 'int', label: 'Update-Requested Re-Reminder Cooldown (Days)', default: 14, min: 1, max: 365, order: 65),
					new SettingsField(key: 'notFoundMonitorEnabled', type: 'bool', label: 'Enable Same-Domain Referrer 404 Monitor', default: true, order: 70),
					new SettingsField(key: 'notFoundMaxEntries', type: 'int', label: 'Max Stored 404 Issues per Site', default: 500, min: 50, max: 5000, order: 75),
					new SettingsField(key: 'notFoundRetentionDays', type: 'int', label: '404 Issue Retention (Days)', default: 30, min: 1, max: 365, order: 80),
					new SettingsField(key: 'notFoundRateLimitPerIpPerMin', type: 'int', label: '404 Monitor Per-IP Rate Limit (/min)', default: 5, min: 1, max: 60, order: 85),
					new SettingsField(key: 'notFoundSiteSurgeLimitPerMin', type: 'int', label: '404 Monitor Site Surge Circuit Breaker (/min)', default: 30, min: 5, max: 500, order: 90),
					new SettingsField(key: 'driftEnabled', type: 'bool', label: 'Enable Scheduled Consent & Script Drift Scanner', default: false, order: 100),
					new SettingsField(key: 'driftMaxPages', type: 'int', label: 'Max Pages per Consent Drift Scan', default: 100, min: 5, max: 500, order: 105),
					new SettingsField(key: 'driftCspWindowDays', type: 'int', label: 'CSP Correlation Lookback Window (Days)', default: 7, min: 1, max: 90, order: 110),
					new SettingsField(key: 'driftCspMinHits', type: 'int', label: 'CSP Correlation Min Hit Threshold', default: 3, min: 1, max: 1000, order: 115),
					new SettingsField(key: 'driftCspMaxNewPerScan', type: 'int', label: 'Max New CSP-Only Drift Issues per Scan', default: 50, min: 1, max: 200, order: 120),
					new SettingsField(key: 'driftHeadlessEnabled', type: 'bool', label: 'Enable Optional Headless Playwright Probe', default: false, order: 125),
					new SettingsField(key: 'brandLintMode', type: 'select', label: 'Brand Voice & Regulatory Linter Mode', default: 'advisory', options: [
						['value' => 'advisory', 'label' => 'Advisory (warn before approval/publish)'],
						['value' => 'strict', 'label' => 'Strict (gate approve/publish transitions on errors)'],
						['value' => 'off', 'label' => 'Off'],
					], order: 130),
					new SettingsField(key: 'brandLintPiiEnabled', type: 'bool', label: 'Enable PII & Secret Detector', default: true, order: 135),
					new SettingsField(key: 'brandLintPiiFlagEmails', type: 'bool', label: 'Flag Email Addresses as PII', default: false, order: 140),
					new SettingsField(key: 'brandLintPiiFlagPhones', type: 'bool', label: 'Flag Phone Numbers as PII', default: false, order: 145),
					new SettingsField(key: 'brandLintAllowPiiOverride', type: 'bool', label: 'Allow Compliance Override for PII Errors', default: false, order: 150),
					new SettingsField(key: 'brandLintAiToneEnabled', type: 'bool', label: 'Enable On-Demand AI Tone Consistency Check', default: true, order: 155),
					new SettingsField(key: 'brandLintOverrideTtlHours', type: 'int', label: 'Compliance Override TTL (Hours)', default: 24, min: 1, max: 168, order: 160),
				],
				pluginSlug: ContentHealthSettings::PLUGIN_SLUG,
				description: 'Pre-publish WCAG 2.2 AA checks, broken-link scanner, staleness review cadence, and same-domain 404 monitor settings.',
			),
		];
	}
}
