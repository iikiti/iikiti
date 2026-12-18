<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Entity\EditorialComment;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentMention;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentThread;

final class EditorialCommentsTableProvider implements TableProviderInterface
{
	/**
	 * @return list<TableDefinition>
	 */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'editorial_comment_threads',
				owner: EditorialCommentsBundle::PLUGIN_SLUG,
				label: 'Editorial Comment Threads',
				entityClass: EditorialCommentThread::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('context_type', 'string', 'Context Type', filterable: true, selectable: true),
					new TableColumnDefinition('context_id', 'bigint', 'Context ID', filterable: true, selectable: true),
					new TableColumnDefinition('content_locale', 'string', 'Content Locale', filterable: true, selectable: true),
					new TableColumnDefinition('block_id', 'string', 'Block ID', filterable: true, selectable: true),
					new TableColumnDefinition('block_label_snapshot', 'string', 'Block Label', selectable: true),
					new TableColumnDefinition('status', 'string', 'Status', filterable: true, selectable: true),
					new TableColumnDefinition('workflow_instance_id', 'bigint', 'Workflow Instance ID', filterable: true, selectable: true),
					new TableColumnDefinition('reply_count', 'integer', 'Reply Count', sortable: true, selectable: true),
					new TableColumnDefinition('last_activity_at', 'datetime', 'Last Activity At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'editorial_comments',
				owner: EditorialCommentsBundle::PLUGIN_SLUG,
				label: 'Editorial Comments',
				entityClass: EditorialComment::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('thread_id', 'bigint', 'Thread ID', filterable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, selectable: true),
					new TableColumnDefinition('author_user_id', 'bigint', 'Author User ID', filterable: true, selectable: true),
					new TableColumnDefinition('author_display_name', 'string', 'Author Name', selectable: true),
					new TableColumnDefinition('body', 'text', 'Body', selectable: false, sensitive: true),
					new TableColumnDefinition('edited_at', 'datetime', 'Edited At', sortable: true, selectable: true),
					new TableColumnDefinition('deleted_at', 'datetime', 'Deleted At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
			new TableDefinition(
				name: 'editorial_comment_mentions',
				owner: EditorialCommentsBundle::PLUGIN_SLUG,
				label: 'Editorial Comment Mentions',
				entityClass: EditorialCommentMention::class,
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID', filterable: true, sortable: true, selectable: true),
					new TableColumnDefinition('comment_id', 'bigint', 'Comment ID', filterable: true, selectable: true),
					new TableColumnDefinition('thread_id', 'bigint', 'Thread ID', filterable: true, selectable: true),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID', filterable: true, selectable: true),
					new TableColumnDefinition('mentioned_user_id', 'bigint', 'Mentioned User ID', filterable: true, selectable: true),
					new TableColumnDefinition('workflow_task_id', 'bigint', 'Workflow Task ID', filterable: true, selectable: true),
					new TableColumnDefinition('notified_at', 'datetime', 'Notified At', sortable: true, selectable: true),
					new TableColumnDefinition('created_at', 'datetime', 'Created At', sortable: true, selectable: true),
				],
			),
		];
	}
}
