<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthBrokenLink;
use iikiti\Extension\ContentHealth\Entity\ContentHealthComplianceOverride;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentAllowlist;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftIssue;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftScan;
use iikiti\Extension\ContentHealth\Entity\ContentHealthGlossaryTerm;
use iikiti\Extension\ContentHealth\Entity\ContentHealthLinkScan;
use iikiti\Extension\ContentHealth\Entity\ContentHealthNotFoundIssue;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Entity\ContentHealthStyleGuide;

final class ContentHealthTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'content_health_link_scans',
				owner: 'iikiti-content-health',
				label: 'Content Health Link Scans',
				entityClass: ContentHealthLinkScan::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('trigger_type', 'string', 'Trigger Type', filterable: true, selectable: true),
					new TableColumnDefinition('sources_scanned', 'integer', 'Sources Scanned', sortable: true, selectable: true),
					new TableColumnDefinition('links_checked', 'integer', 'Links Checked', sortable: true, selectable: true),
					new TableColumnDefinition('broken_count', 'integer', 'Broken Count', sortable: true, selectable: true),
					new TableColumnDefinition('started_at', 'datetime', 'Started At', sortable: true, selectable: true),
					new TableColumnDefinition('finished_at', 'datetime', 'Finished At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_broken_links',
				owner: 'iikiti-content-health',
				label: 'Content Health Broken Links',
				entityClass: ContentHealthBrokenLink::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('source_type', 'string', 'Source Type', filterable: true, selectable: true),
					new TableColumnDefinition('source_id', 'bigint', 'Source ID', filterable: true, selectable: true),
					new TableColumnDefinition('source_title', 'string', 'Source Title', selectable: true),
					new TableColumnDefinition('source_path', 'string', 'Source Path', selectable: true),
					new TableColumnDefinition('target_url', 'string', 'Target URL', filterable: true, selectable: true),
					new TableColumnDefinition('link_scope', 'string', 'Link Scope', filterable: true, selectable: true),
					new TableColumnDefinition('http_status', 'integer', 'HTTP Status', filterable: true, selectable: true),
					new TableColumnDefinition('failure_reason', 'string', 'Failure Reason', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, selectable: true),
					new TableColumnDefinition('consecutive_failures', 'integer', 'Consecutive Failures', sortable: true, selectable: true),
					new TableColumnDefinition('last_checked_at', 'datetime', 'Last Checked At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_review_policies',
				owner: 'iikiti-content-health',
				label: 'Content Health Review Policies',
				entityClass: ContentHealthReviewPolicy::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('name', 'string', 'Name', filterable: true, selectable: true),
					new TableColumnDefinition('content_type', 'string', 'Content Type', filterable: true, selectable: true),
					new TableColumnDefinition('path_prefix', 'string', 'Path Prefix', filterable: true, selectable: true),
					new TableColumnDefinition('cadence_days', 'integer', 'Cadence Days', sortable: true, selectable: true),
					new TableColumnDefinition('assignee_type', 'string', 'Assignee Type', filterable: true, selectable: true),
					new TableColumnDefinition('assignee_role_key', 'string', 'Assignee Role', filterable: true, selectable: true),
					new TableColumnDefinition('priority', 'integer', 'Priority', sortable: true, selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_review_states',
				owner: 'iikiti-content-health',
				label: 'Content Health Review States',
				entityClass: ContentHealthReviewState::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('object_type', 'string', 'Object Type', filterable: true, selectable: true),
					new TableColumnDefinition('object_id', 'bigint', 'Object ID', filterable: true, selectable: true),
					new TableColumnDefinition('cadence_override_days', 'integer', 'Cadence Override', selectable: true),
					new TableColumnDefinition('last_reviewed_at', 'datetime', 'Last Reviewed At', sortable: true, selectable: true),
					new TableColumnDefinition('next_review_due_at', 'datetime', 'Next Review Due At', sortable: true, selectable: true),
					new TableColumnDefinition('last_review_outcome', 'string', 'Last Review Outcome', filterable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_not_found_issues',
				owner: 'iikiti-content-health',
				label: 'Content Health Visitor 404 Issues',
				entityClass: ContentHealthNotFoundIssue::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('path', 'string', 'Path', filterable: true, selectable: true),
					new TableColumnDefinition('referrer_path', 'string', 'Referrer Path', filterable: true, selectable: true),
					new TableColumnDefinition('referrer_object_id', 'bigint', 'Referrer Object ID', filterable: true, selectable: true),
					new TableColumnDefinition('priority', 'string', 'Priority', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, selectable: true),
					new TableColumnDefinition('hit_count', 'bigint', 'Hit Count', sortable: true, selectable: true),
					new TableColumnDefinition('first_seen_at', 'datetime', 'First Seen At', sortable: true, selectable: true),
					new TableColumnDefinition('last_seen_at', 'datetime', 'Last Seen At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_consent_drift_scans',
				owner: 'iikiti-content-health',
				label: 'Content Health Consent Drift Scans',
				entityClass: ContentHealthConsentDriftScan::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('trigger_type', 'string', 'Trigger Type', filterable: true, selectable: true),
					new TableColumnDefinition('pages_scanned', 'integer', 'Pages Scanned', sortable: true, selectable: true),
					new TableColumnDefinition('csp_reports_correlated', 'integer', 'CSP Reports Correlated', sortable: true, selectable: true),
					new TableColumnDefinition('headless_used', 'boolean', 'Headless Used', filterable: true, selectable: true),
					new TableColumnDefinition('findings_opened', 'integer', 'Findings Opened', sortable: true, selectable: true),
					new TableColumnDefinition('findings_resolved', 'integer', 'Findings Resolved', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_consent_drift_issues',
				owner: 'iikiti-content-health',
				label: 'Content Health Consent Drift Issues',
				entityClass: ContentHealthConsentDriftIssue::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('finding_type', 'string', 'Finding Type', filterable: true, selectable: true),
					new TableColumnDefinition('severity', 'string', 'Severity', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('identifier', 'string', 'Identifier', filterable: true, selectable: true),
					new TableColumnDefinition('origin', 'string', 'Origin', filterable: true, selectable: true),
					new TableColumnDefinition('csp_violation_count', 'integer', 'CSP Violations', sortable: true, selectable: true),
					new TableColumnDefinition('matched_known_vendor', 'string', 'Known Vendor', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('first_detected_at', 'datetime', 'First Detected At', sortable: true, selectable: true),
					new TableColumnDefinition('last_detected_at', 'datetime', 'Last Detected At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_consent_allowlist',
				owner: 'iikiti-content-health',
				label: 'Content Health Consent Allowlist',
				entityClass: ContentHealthConsentAllowlist::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('entry_type', 'string', 'Entry Type', filterable: true, selectable: true),
					new TableColumnDefinition('pattern', 'string', 'Pattern', filterable: true, selectable: true),
					new TableColumnDefinition('reason', 'string', 'Reason', selectable: true),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_style_guides',
				owner: 'iikiti-content-health',
				label: 'Content Health Style Guides',
				entityClass: ContentHealthStyleGuide::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('locale', 'string', 'Locale', filterable: true, selectable: true),
					new TableColumnDefinition('formality', 'string', 'Formality', filterable: true, selectable: true),
					new TableColumnDefinition('reading_level_target', 'integer', 'Reading Level Target', selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_glossary_terms',
				owner: 'iikiti-content-health',
				label: 'Content Health Glossary Terms',
				entityClass: ContentHealthGlossaryTerm::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('locale', 'string', 'Locale', filterable: true, selectable: true),
					new TableColumnDefinition('phrase', 'string', 'Phrase', filterable: true, selectable: true),
					new TableColumnDefinition('preferred_replacement', 'string', 'Preferred Replacement', selectable: true),
					new TableColumnDefinition('rule_type', 'string', 'Rule Type', filterable: true, selectable: true),
					new TableColumnDefinition('severity', 'string', 'Severity', filterable: true, selectable: true),
					new TableColumnDefinition('category', 'string', 'Category', filterable: true, selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_regulatory_rules',
				owner: 'iikiti-content-health',
				label: 'Content Health Regulatory Rules',
				entityClass: ContentHealthRegulatoryRule::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('locale', 'string', 'Locale', filterable: true, selectable: true),
					new TableColumnDefinition('name', 'string', 'Name', filterable: true, selectable: true),
					new TableColumnDefinition('rule_kind', 'string', 'Rule Kind', filterable: true, selectable: true),
					new TableColumnDefinition('severity', 'string', 'Severity', filterable: true, selectable: true),
					new TableColumnDefinition('content_type', 'string', 'Content Type', filterable: true, selectable: true),
					new TableColumnDefinition('path_prefix', 'string', 'Path Prefix', filterable: true, selectable: true),
					new TableColumnDefinition('priority', 'integer', 'Priority', sortable: true, selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'content_health_compliance_overrides',
				owner: 'iikiti-content-health',
				label: 'Content Health Compliance Overrides',
				entityClass: ContentHealthComplianceOverride::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('object_type', 'string', 'Object Type', filterable: true, selectable: true),
					new TableColumnDefinition('object_id', 'bigint', 'Object ID', filterable: true, selectable: true),
					new TableColumnDefinition('content_locale', 'string', 'Locale', filterable: true, selectable: true),
					new TableColumnDefinition('content_hash', 'string', 'Content Hash', selectable: true),
					new TableColumnDefinition('granted_by_user_id', 'bigint', 'Granted By', filterable: true, selectable: true),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
		];
	}
}
