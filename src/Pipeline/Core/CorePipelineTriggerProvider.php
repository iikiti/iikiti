<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Core;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

final class CorePipelineTriggerProvider implements PipelineTriggerProviderInterface
{
	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	public function getTriggers(): array
	{
		return [
			// Core Server Triggers
			new PipelineTriggerDescriptor(
				key: 'core.login.authenticated',
				label: 'Primary Login Authenticated',
				group: 'Authentication',
				executionModes: [PipelineExecutionMode::INTERACTIVE],
				outputSockets: [
					new PipelineSocketDefinition('session', 'Auth Session', 'output', 'core.auth_session', maxConnections: null, sensitive: true),
					new PipelineSocketDefinition('user', 'User', 'output', 'core.user', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: 'core.user.created',
				label: 'User Created',
				group: 'Users',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('user', 'User', 'output', 'core.user', maxConnections: null),
					new PipelineSocketDefinition('email', 'Email', 'output', 'core.email', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.user.deactivated',
				label: 'User Deactivated',
				group: 'Users',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('user', 'User', 'output', 'core.user', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.user.password_reset_requested',
				label: 'Password Reset Requested',
				group: 'Users',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('user', 'User', 'output', 'core.user', maxConnections: null),
					new PipelineSocketDefinition('email', 'Email', 'output', 'core.email', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.firewall.blocked',
				label: 'Firewall Request Blocked',
				group: 'Security',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Event Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.pipeline.failed',
				label: 'Pipeline Run Failed',
				group: 'System',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('error', 'Error Details', 'output', 'core.error', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.plugin.external_update_available',
				label: 'External Plugin Update Available',
				group: 'Plugins',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Update Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.workflow.transitioned',
				label: 'Workflow Transitioned',
				group: 'Editorial & Workflows',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Transition Event', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.workflow.task_assigned',
				label: 'Workflow Task Assigned',
				group: 'Editorial & Workflows',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Task Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.search.merchandising_updated',
				label: 'Search Merchandising Updated',
				group: 'Search',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Change Summary', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.page.paths_changed',
				label: 'Page Paths Changed',
				group: 'Content',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Path Change', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.site.created',
				label: 'Site Created',
				group: 'Sites',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Site Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.site.provisioned',
				label: 'Site Provisioned',
				group: 'Sites',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Provisioning Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.site.status_changed',
				label: 'Site Status Changed',
				group: 'Sites',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Status Change Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.site.deleted',
				label: 'Site Deleted',
				group: 'Sites',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('record', 'Deleted Site Details', 'output', 'core.record', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.content.published',
				label: 'Content Published',
				group: 'Content',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('content', 'Content Object', 'output', 'core.content_object', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.asset.uploaded',
				label: 'Digital Asset Uploaded',
				group: 'Digital Assets',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('asset', 'Digital Asset', 'output', 'core.digital_asset', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.asset.processed',
				label: 'Digital Asset Processed',
				group: 'Digital Assets',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('asset', 'Digital Asset', 'output', 'core.digital_asset', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.asset.variant_edited',
				label: 'Digital Asset Derived Variant Saved',
				group: 'Digital Assets',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('asset', 'Digital Asset', 'output', 'core.digital_asset', maxConnections: null),
					new PipelineSocketDefinition('variantKey', 'Variant Key', 'output', 'core.string', maxConnections: null),
				],
			),
			new PipelineTriggerDescriptor(
				key: 'core.trigger.notification_created',
				label: 'Notification Created',
				group: 'Notifications',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('notificationId', 'Notification ID', 'output', 'core.number', maxConnections: null),
					new PipelineSocketDefinition('category', 'Category', 'output', 'core.string', maxConnections: null),
					new PipelineSocketDefinition('severity', 'Severity', 'output', 'core.string', maxConnections: null),
				],
			),

			// Front-End (In-Browser) Triggers
			new PipelineTriggerDescriptor(
				key: 'frontend.user.first_interaction',
				label: 'First User Interaction (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('timestamp', 'Timestamp', 'output', 'core.number', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.page.loaded',
				label: 'Page Loaded (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('url', 'Page URL', 'output', 'core.url', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.page.scroll_depth',
				label: 'Scroll Depth Reached (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('percent', 'Scroll Percent', 'output', 'core.number', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.page.time_on_page',
				label: 'Time on Page (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('seconds', 'Elapsed Seconds', 'output', 'core.number', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.element.clicked',
				label: 'Element Clicked (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('event', 'DOM Event', 'output', 'core.dom_event', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.element.visible',
				label: 'Element Visible (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('event', 'Visibility Event', 'output', 'core.dom_event', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.exit_intent',
				label: 'Exit Intent (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('timestamp', 'Timestamp', 'output', 'core.number', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
			new PipelineTriggerDescriptor(
				key: 'frontend.consent.changed',
				label: 'Consent Preferences Changed (Browser)',
				group: 'Front-End Triggers',
				executionModes: [PipelineExecutionMode::FRONTEND],
				outputSockets: [
					new PipelineSocketDefinition('categories', 'Granted Categories', 'output', 'core.list', maxConnections: null),
				],
				accessPolicy: PipelineAccessPolicy::PUBLIC,
			),
		];
	}
}
