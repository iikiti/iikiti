<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\BrandPortal\Entity\BrandDownloadRequest;
use iikiti\Extension\BrandPortal\Entity\BrandPortal;
use iikiti\Extension\BrandPortal\Entity\BrandReviewFeedback;
use iikiti\Extension\BrandPortal\Entity\BrandShareLink;

final class BrandPortalTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'brand_portals',
				owner: 'iikiti-brand-portal',
				label: 'Brand Portals',
				entityClass: BrandPortal::class,
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('slug', 'string', 'Slug', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('title', 'string', 'Title', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('enabled', 'boolean', 'Enabled', filterable: true, selectable: true),
					new TableColumnDefinition('access_mode', 'string', 'Access Mode', filterable: true, selectable: true),
					new TableColumnDefinition('passcode_hash', 'string', 'Passcode Hash', filterable: false, sortable: false, selectable: false, sensitive: true),
					new TableColumnDefinition('sync_design_tokens', 'boolean', 'Sync Design Tokens', filterable: true, selectable: true),
					new TableColumnDefinition('require_download_approval', 'boolean', 'Require Approval', filterable: true, selectable: true),
					new TableColumnDefinition('watermark_previews', 'boolean', 'Watermark Previews', filterable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'brand_portal_share_links',
				owner: 'iikiti-brand-portal',
				label: 'Brand Portal Share Links',
				entityClass: BrandShareLink::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('collection_id', 'bigint', 'Collection ID', filterable: true, selectable: true),
					new TableColumnDefinition('label', 'string', 'Label', filterable: true, selectable: true),
					new TableColumnDefinition('token_prefix', 'string', 'Token Prefix', filterable: true, selectable: true),
					new TableColumnDefinition('token_hash', 'string', 'Token Hash', filterable: false, sortable: false, selectable: false, sensitive: true),
					new TableColumnDefinition('passcode_hash', 'string', 'Passcode Hash', filterable: false, sortable: false, selectable: false, sensitive: true),
					new TableColumnDefinition('expires_at', 'datetime', 'Expires At', sortable: true, selectable: true),
					new TableColumnDefinition('revoked_at', 'datetime', 'Revoked At', sortable: true, selectable: true),
					new TableColumnDefinition('view_count', 'integer', 'Views', sortable: true, selectable: true),
					new TableColumnDefinition('download_count', 'integer', 'Downloads', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'brand_portal_download_requests',
				owner: 'iikiti-brand-portal',
				label: 'Brand Portal Download Requests',
				entityClass: BrandDownloadRequest::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('requester_name', 'string', 'Requester Name', filterable: true, selectable: true),
					new TableColumnDefinition('requester_email', 'string', 'Requester Email', filterable: true, selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('grant_token_hash', 'string', 'Grant Token Hash', filterable: false, sortable: false, selectable: false, sensitive: true),
					new TableColumnDefinition('grant_expires_at', 'datetime', 'Grant Expires At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'brand_portal_review_feedback',
				owner: 'iikiti-brand-portal',
				label: 'Brand Portal Review Feedback',
				entityClass: BrandReviewFeedback::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('share_link_id', 'bigint', 'Share Link ID', filterable: true, selectable: true),
					new TableColumnDefinition('asset_id', 'bigint', 'Asset ID', filterable: true, selectable: true),
					new TableColumnDefinition('reviewer_name', 'string', 'Reviewer Name', filterable: true, selectable: true),
					new TableColumnDefinition('decision', 'string', 'Decision', filterable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
		];
	}
}
