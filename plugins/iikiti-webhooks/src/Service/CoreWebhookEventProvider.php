<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

/**
 * Registers all built-in iikiti CMS domain events available for webhook subscriptions.
 */
final readonly class CoreWebhookEventProvider implements WebhookEventProviderInterface
{
	#[\Override]
	public function getWebhookEvents(): array
	{
		return [
			// Content Publishing
			new WebhookEventDescriptor('content.published', 'content', 'Content Published', 'Triggered after a page, custom content entry, or publishable object is published.', ['object_type' => 'page', 'object_id' => 42, 'slug' => 'about', 'was_scheduled' => false]),
			new WebhookEventDescriptor('content.unpublished', 'content', 'Content Unpublished', 'Triggered after a publishable object is taken offline.', ['object_type' => 'page', 'object_id' => 42, 'was_scheduled' => false]),
			new WebhookEventDescriptor('content.archived', 'content', 'Content Archived', 'Triggered after a publishable object is archived.', ['object_type' => 'page', 'object_id' => 42]),
			new WebhookEventDescriptor('content.scheduled', 'content', 'Content Scheduled', 'Triggered after a publishable object is scheduled for future publication.', ['object_type' => 'page', 'object_id' => 42, 'scheduled_at' => '2026-12-05T12:00:00+00:00']),
			new WebhookEventDescriptor('content.release.published', 'content', 'Content Release Published', 'Triggered after a Coordinated Content Release bundle is atomically published.', ['release_id' => 12, 'name' => 'Q4 Launch', 'item_count' => 8, 'was_scheduled' => false]),
			new WebhookEventDescriptor('content.release.rolled_back', 'content', 'Content Release Rolled Back', 'Triggered after a published Coordinated Content Release bundle is atomically rolled back.', ['release_id' => 12, 'name' => 'Q4 Launch', 'item_count' => 8]),
			new WebhookEventDescriptor('page.paths_changed', 'content', 'Page Paths Changed', 'Triggered when one or more page URL paths change.', ['changes' => [['page_id' => 42, 'old_path' => '/old', 'new_path' => '/new']]]),
			new WebhookEventDescriptor('content_type.schema_migrated', 'content', 'Content Type Schema Migrated', 'Triggered after a Custom Content Type schema migration completes or is restored.', ['contentTypeId' => 7, 'siteId' => 1, 'slug' => 'event', 'logicalType' => 'ct_event', 'fromVersion' => 1, 'toVersion' => 2, 'runId' => 15, 'action' => 'migrated', 'changeKinds' => ['rename'], 'affectedEntries' => 42]),

			// Digital Assets
			new WebhookEventDescriptor('digital_asset.created', 'digital_asset', 'Digital Asset Created', 'Triggered when a new digital asset is uploaded or created.', ['asset_id' => 101, 'mime_type' => 'image/jpeg']),
			new WebhookEventDescriptor('digital_asset.updated', 'digital_asset', 'Digital Asset Updated', 'Triggered when a digital asset is updated.', ['asset_id' => 101]),
			new WebhookEventDescriptor('digital_asset.deleted', 'digital_asset', 'Digital Asset Deleted', 'Triggered when a digital asset is deleted.', ['asset_id' => 101]),
			new WebhookEventDescriptor('digital_asset.replaced', 'digital_asset', 'Digital Asset Replaced', 'Triggered when a digital asset binary is replaced or rolled back.', ['asset_id' => 101]),
			new WebhookEventDescriptor('digital_asset.expired', 'digital_asset', 'Digital Asset Expired', 'Triggered when a digital asset reaches its expiration date.', ['asset_id' => 101]),
			new WebhookEventDescriptor('digital_asset.processing_started', 'digital_asset', 'Asset Processing Started', 'Triggered when asynchronous asset processing begins.', ['asset_id' => 101]),
			new WebhookEventDescriptor('digital_asset.processing_completed', 'digital_asset', 'Asset Processing Completed', 'Triggered when asynchronous asset processing finishes.', ['asset_id' => 101]),
			new WebhookEventDescriptor('digital_asset.processing_failed', 'digital_asset', 'Asset Processing Failed', 'Triggered when asynchronous asset processing fails.', ['asset_id' => 101]),

			// Search
			new WebhookEventDescriptor('search.index_created', 'search', 'Search Index Created', 'Triggered when a search index is created.', ['index_slug' => 'site_content']),
			new WebhookEventDescriptor('search.index_dropped', 'search', 'Search Index Dropped', 'Triggered when a search index is dropped.', ['index_slug' => 'site_content']),
			new WebhookEventDescriptor('search.index_rebuilt', 'search', 'Search Index Rebuilt', 'Triggered when a search index is rebuilt.', ['index_slug' => 'site_content']),

			// Workflow
			new WebhookEventDescriptor('workflow.initialized', 'workflow', 'Workflow Initialized', 'Triggered when a workflow is initialized.', ['workflow_name' => 'editorial']),
			new WebhookEventDescriptor('workflow.completed', 'workflow', 'Workflow Completed', 'Triggered when a workflow completes.', ['workflow_name' => 'editorial']),
			new WebhookEventDescriptor('workflow.step.next', 'workflow', 'Workflow Step Advanced', 'Triggered when a workflow advances to the next step.', ['workflow_name' => 'editorial', 'step' => 'review']),
			new WebhookEventDescriptor('workflow.step.validation_failed', 'workflow', 'Workflow Step Validation Failed', 'Triggered when a workflow step fails validation.', ['workflow_name' => 'editorial', 'step' => 'review']),
			new WebhookEventDescriptor('workflow.instance.resumed', 'workflow', 'Workflow Instance Resumed', 'Triggered when a paused workflow instance resumes.', ['instance_id' => 7]),

			// Security
			new WebhookEventDescriptor('firewall.security_event', 'security', 'Firewall Security Event', 'Triggered on sanitized WAF/firewall security findings (never includes raw headers, cookies, or bodies).', ['action' => 'block', 'finding_count' => 1, 'method' => 'POST', 'path' => '/login']),

			// System
			new WebhookEventDescriptor('plugin.installed', 'system', 'Plugin Installed', 'Triggered when a plugin is installed.', ['plugin_slug' => 'iikiti-redirects']),
			new WebhookEventDescriptor('plugin.activated', 'system', 'Plugin Activated', 'Triggered when a plugin is activated for a site.', ['plugin_slug' => 'iikiti-redirects']),
			new WebhookEventDescriptor('plugin.deactivated', 'system', 'Plugin Deactivated', 'Triggered when a plugin is deactivated for a site.', ['plugin_slug' => 'iikiti-redirects']),
			new WebhookEventDescriptor('plugin.updated', 'system', 'Plugin Updated', 'Triggered when a plugin is updated.', ['plugin_slug' => 'iikiti-redirects']),
			new WebhookEventDescriptor('plugin.uninstalled', 'system', 'Plugin Uninstalled', 'Triggered when a plugin is uninstalled.', ['plugin_slug' => 'iikiti-redirects']),
			new WebhookEventDescriptor('webhook.test', 'system', 'Webhook Test Ping', 'Manual test delivery triggered from the Admin UI or CLI.', ['message' => 'Test webhook delivery from iikiti CMS.']),
		];
	}
}
