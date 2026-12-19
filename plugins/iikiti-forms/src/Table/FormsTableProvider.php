<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Table;

use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableForeignKey;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormDraft;
use iikiti\Extension\Forms\Entity\FormRevision;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Entity\FormSubmissionDocument;

final class FormsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'form_definitions',
				owner: 'iikiti-forms',
				label: 'Form Definitions',
				entityClass: FormDefinition::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('slug', 'string', 'Slug'),
					new TableColumnDefinition('title', 'string', 'Title'),
					new TableColumnDefinition('description', 'string', 'Description'),
					new TableColumnDefinition('form_type', 'string', 'Form Type'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('ajax_enabled', 'boolean', 'AJAX Enabled'),
					new TableColumnDefinition('fields_schema', 'json', 'Fields Schema'),
					new TableColumnDefinition('type_config', 'json', 'Type Config'),
					new TableColumnDefinition('a11y_config', 'json', 'A11y Config'),
					new TableColumnDefinition('confirmation_config', 'json', 'Confirmation Config'),
					new TableColumnDefinition('spam_config', 'json', 'Spam Config'),
					new TableColumnDefinition('upload_config', 'json', 'Upload Config'),
					new TableColumnDefinition('retention_config', 'json', 'Retention Config'),
					new TableColumnDefinition('save_resume_config', 'json', 'Save & Resume Config'),
					new TableColumnDefinition('pdf_config', 'json', 'PDF Config'),
					new TableColumnDefinition('object_mappings', 'json', 'Object Mappings'),
					new TableColumnDefinition('capture_workflow_key', 'string', 'Capture Workflow Key'),
					new TableColumnDefinition('version', 'integer', 'Version'),
					new TableColumnDefinition('content_epoch', 'integer', 'Content Epoch'),
					new TableColumnDefinition('editing_mode', 'string', 'Editing Mode'),
					new TableColumnDefinition('last_captured_hash', 'string', 'Last Captured Hash'),
					new TableColumnDefinition('last_saved_by', 'bigint', 'Last Saved By'),
					new TableColumnDefinition('last_saved_at', 'datetime', 'Last Saved At'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'form_confirmations',
				owner: 'iikiti-forms',
				label: 'Form Confirmations',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('form_id', 'bigint', 'Form ID'),
					new TableColumnDefinition('name', 'string', 'Name'),
					new TableColumnDefinition('is_default', 'boolean', 'Is Default'),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled'),
					new TableColumnDefinition('priority', 'integer', 'Priority'),
					new TableColumnDefinition('mode', 'string', 'Mode'),
					new TableColumnDefinition('message', 'string', 'Message'),
					new TableColumnDefinition('redirect_url', 'string', 'Redirect URL'),
					new TableColumnDefinition('redirect_page_id', 'bigint', 'Redirect Page ID'),
					new TableColumnDefinition('pass_query_params', 'json', 'Pass Query Params'),
					new TableColumnDefinition('conditions', 'json', 'Conditions'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
				foreignKeys: [
					new TableForeignKey(column: 'form_id', targetType: FormDefinition::class, nullable: false),
					new TableForeignKey(column: 'redirect_page_id', targetType: Page::class, nullable: true),
				],
			),
			new TableDefinition(name: 'form_site_settings', owner: 'iikiti-forms', label: 'Form Site Settings', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_notification_rules', owner: 'iikiti-forms', label: 'Form Notification Rules', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_notification_assignments', owner: 'iikiti-forms', label: 'Form Notification Assignments', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_webhook_bindings', owner: 'iikiti-forms', label: 'Form Webhook Bindings', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_integration_rules', owner: 'iikiti-forms', label: 'Form Integration Rules', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_integration_assignments', owner: 'iikiti-forms', label: 'Form Integration Assignments', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_submissions', owner: 'iikiti-forms', label: 'Form Submissions', entityClass: FormSubmission::class, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(
				name: 'form_drafts',
				owner: 'iikiti-forms',
				label: 'Form Drafts',
				entityClass: FormDraft::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('form_id', 'bigint', 'Form ID'),
					new TableColumnDefinition('draft_uuid', 'string', 'Draft UUID'),
					new TableColumnDefinition('token_hash', 'string', 'Token Hash', sensitive: true),
					new TableColumnDefinition('recipient_email_hash', 'string', 'Recipient Email Hash', sensitive: true),
					new TableColumnDefinition('recipient_email', 'string', 'Recipient Email', sensitive: true),
					new TableColumnDefinition('payload', 'json', 'Draft Payload', sensitive: true),
					new TableColumnDefinition('pipeline_slug', 'string', 'Pipeline Slug'),
					new TableColumnDefinition('pipeline_state', 'json', 'Pipeline State', sensitive: true),
					new TableColumnDefinition('pipeline_policy_fingerprint', 'string', 'Pipeline Policy Fingerprint'),
					new TableColumnDefinition('current_step', 'string', 'Current Step'),
					new TableColumnDefinition('status', 'string', 'Status'),
					new TableColumnDefinition('resumed_count', 'integer', 'Resumed Count'),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At'),
					new TableColumnDefinition('completed_submission_id', 'bigint', 'Completed Submission ID'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
					new TableColumnDefinition('updated_at', 'datetime', 'Updated At'),
				],
			),
			new TableDefinition(
				name: 'form_submission_documents',
				owner: 'iikiti-forms',
				label: 'Form Submission Documents',
				entityClass: FormSubmissionDocument::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('form_id', 'bigint', 'Form ID'),
					new TableColumnDefinition('submission_id', 'bigint', 'Submission ID'),
					new TableColumnDefinition('document_uuid', 'string', 'Document UUID'),
					new TableColumnDefinition('template_key', 'string', 'Template Key'),
					new TableColumnDefinition('storage_key', 'string', 'Storage Key'),
					new TableColumnDefinition('filename', 'string', 'Filename'),
					new TableColumnDefinition('mime_type', 'string', 'MIME Type'),
					new TableColumnDefinition('size_bytes', 'integer', 'Size Bytes'),
					new TableColumnDefinition('sha256', 'string', 'SHA-256'),
					new TableColumnDefinition('download_token_hash', 'string', 'Download Token Hash', sensitive: true),
					new TableColumnDefinition('download_expires_at', 'datetime', 'Download Expires At'),
					new TableColumnDefinition('created_at', 'datetime', 'Created At'),
				],
			),
			new TableDefinition(name: 'form_submission_attachments', owner: 'iikiti-forms', label: 'Form Submission Attachments', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_submission_notes', owner: 'iikiti-forms', label: 'Form Submission Notes', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_notification_deliveries', owner: 'iikiti-forms', label: 'Form Notification Deliveries', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_integration_deliveries', owner: 'iikiti-forms', label: 'Form Integration Deliveries', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_spam_identifiers', owner: 'iikiti-forms', label: 'Form Spam Identifiers', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::ENABLED),
			new TableDefinition(name: 'form_spam_identifier_submissions', owner: 'iikiti-forms', label: 'Form Spam Identifier Submissions', exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_revisions', owner: 'iikiti-forms', label: 'Form Revisions', entityClass: FormRevision::class, exportPolicy: TableExportPolicy::EXCLUDED, siteColumn: 'site_id', auditPolicy: TableAuditPolicy::DISABLED),
			new TableDefinition(name: 'form_revision_heads', owner: 'iikiti-forms', label: 'Form Revision Heads', primaryKeyColumns: ['form_id'], autoIncrementPrimaryKey: false, exportPolicy: TableExportPolicy::EXCLUDED, auditPolicy: TableAuditPolicy::DISABLED),
		];
	}
}
