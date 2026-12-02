<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

/**
 * Builds the built-in core editorial publishing workflow graphs:
 * - `content_publishing` (Draft -> In Review -> Approved -> Scheduled -> Published -> Archived)
 * - `content_publishing_direct` (optional direct-publish workflow for admins/site managers)
 */
final class ContentPublishingGraphFactory
{
	public const WORKFLOW_KEY = 'content_publishing';
	public const DIRECT_WORKFLOW_KEY = 'content_publishing_direct';
	public const POLICY_KEY = 'core.content_publishing';

	/** @return array<string,mixed> */
	public static function editorialGraph(): array
	{
		return [
			'type' => 'workflow',
			'places' => [
				[
					'id' => 'draft',
					'metadata' => [
						'label' => 'Draft',
						'publishingRole' => 'draft',
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
							'allowCreator' => true,
						],
					],
				],
				[
					'id' => 'in_review',
					'metadata' => [
						'label' => 'In Review',
						'publishingRole' => 'review',
						'humanTask' => [
							'roleKey' => 'ROLE_EDITOR',
							'label' => 'Review content for publishing',
						],
						'form' => [
							'fields' => [
								[
									'name' => 'review_note',
									'type' => 'textarea',
									'label' => 'Review notes',
									'required' => false,
								],
							],
						],
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
							'allowCreator' => true,
							'allowTaskAssignee' => true,
						],
					],
				],
				[
					'id' => 'approved',
					'metadata' => [
						'label' => 'Approved',
						'publishingRole' => 'approved',
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
							'allowCreator' => true,
						],
					],
				],
				[
					'id' => 'scheduled',
					'metadata' => [
						'label' => 'Scheduled',
						'publishingRole' => 'scheduled',
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
							'allowCreator' => true,
						],
					],
				],
				[
					'id' => 'published',
					'metadata' => [
						'label' => 'Published',
						'publishingRole' => 'published',
						'liveState' => true,
						'visibility' => [
							'public' => true,
						],
					],
				],
				[
					'id' => 'archived',
					'metadata' => [
						'label' => 'Archived',
						'publishingRole' => 'archived',
						'liveState' => false,
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
						],
					],
				],
			],
			'transitions' => [
				[
					'name' => 'submit_for_review',
					'from' => ['draft'],
					'to' => ['in_review'],
					'metadata' => [
						'label' => 'Submit for review',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.submit_for_review',
						'guardKeys' => ['core.content_publishing.write'],
					],
				],
				[
					'name' => 'request_changes',
					'from' => ['in_review'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Request changes',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.request_changes',
					],
				],
				[
					'name' => 'approve',
					'from' => ['in_review'],
					'to' => ['approved'],
					'metadata' => [
						'label' => 'Approve',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.approve',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'return_to_draft',
					'from' => ['approved'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Return to draft',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.return_to_draft',
						'guardKeys' => ['core.content_publishing.write'],
					],
				],
				[
					'name' => 'schedule',
					'from' => ['approved'],
					'to' => ['scheduled'],
					'metadata' => [
						'label' => 'Schedule publish',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.schedule',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'reschedule',
					'from' => ['scheduled'],
					'to' => ['scheduled'],
					'metadata' => [
						'label' => 'Reschedule',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.schedule',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'cancel_schedule',
					'from' => ['scheduled'],
					'to' => ['approved'],
					'metadata' => [
						'label' => 'Cancel schedule',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.cancel_schedule',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'publish_now',
					'from' => ['approved'],
					'to' => ['published'],
					'metadata' => [
						'label' => 'Publish now',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.publish',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'publish_scheduled',
					'from' => ['scheduled'],
					'to' => ['published'],
					'metadata' => [
						'label' => 'Publish scheduled',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.publish_scheduled',
						'guardKeys' => ['core.content_publishing.publish_or_scheduler'],
					],
				],
				[
					'name' => 'start_new_draft',
					'from' => ['published'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Start new draft',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.start_new_draft',
						'guardKeys' => ['core.content_publishing.write'],
					],
				],
				[
					'name' => 'unpublish',
					'from' => ['published'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Unpublish',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.unpublish',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'unpublish_scheduled',
					'from' => ['published'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Unpublish scheduled',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.unpublish_scheduled',
						'guardKeys' => ['core.content_publishing.publish_or_scheduler'],
					],
				],
				[
					'name' => 'archive',
					'from' => ['published'],
					'to' => ['archived'],
					'metadata' => [
						'label' => 'Archive',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.archive',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'archive_draft',
					'from' => ['draft'],
					'to' => ['archived'],
					'metadata' => [
						'label' => 'Archive draft',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.archive',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
			],
			'initialPlaces' => ['draft'],
			'finalPlaces' => ['archived'],
			'metadata' => [
				'label' => 'Content Publishing',
				'mode' => 'durable',
				'policyKey' => self::POLICY_KEY,
				'contentPublishing' => true,
			],
		];
	}

	/** @return array<string,mixed> */
	public static function directGraph(): array
	{
		return [
			'type' => 'workflow',
			'places' => [
				[
					'id' => 'draft',
					'metadata' => [
						'label' => 'Draft',
						'publishingRole' => 'draft',
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
							'allowCreator' => true,
						],
					],
				],
				[
					'id' => 'scheduled',
					'metadata' => [
						'label' => 'Scheduled',
						'publishingRole' => 'scheduled',
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
							'allowCreator' => true,
						],
					],
				],
				[
					'id' => 'published',
					'metadata' => [
						'label' => 'Published',
						'publishingRole' => 'published',
						'liveState' => true,
						'visibility' => [
							'public' => true,
						],
					],
				],
				[
					'id' => 'archived',
					'metadata' => [
						'label' => 'Archived',
						'publishingRole' => 'archived',
						'liveState' => false,
						'visibility' => [
							'public' => false,
							'permissions' => ['write'],
						],
					],
				],
			],
			'transitions' => [
				[
					'name' => 'schedule',
					'from' => ['draft'],
					'to' => ['scheduled'],
					'metadata' => [
						'label' => 'Schedule publish',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.schedule',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'reschedule',
					'from' => ['scheduled'],
					'to' => ['scheduled'],
					'metadata' => [
						'label' => 'Reschedule',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.schedule',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'cancel_schedule',
					'from' => ['scheduled'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Cancel schedule',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.cancel_schedule',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'publish_now',
					'from' => ['draft'],
					'to' => ['published'],
					'metadata' => [
						'label' => 'Publish now',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.publish',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'publish_scheduled',
					'from' => ['scheduled'],
					'to' => ['published'],
					'metadata' => [
						'label' => 'Publish scheduled',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.publish_scheduled',
						'guardKeys' => ['core.content_publishing.publish_or_scheduler'],
					],
				],
				[
					'name' => 'start_new_draft',
					'from' => ['published'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Start new draft',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.start_new_draft',
						'guardKeys' => ['core.content_publishing.write'],
					],
				],
				[
					'name' => 'unpublish',
					'from' => ['published'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Unpublish',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.unpublish',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'unpublish_scheduled',
					'from' => ['published'],
					'to' => ['draft'],
					'metadata' => [
						'label' => 'Unpublish scheduled',
						'navigation' => 'back',
						'actionKey' => 'core.content_publishing.unpublish_scheduled',
						'guardKeys' => ['core.content_publishing.publish_or_scheduler'],
					],
				],
				[
					'name' => 'archive',
					'from' => ['published'],
					'to' => ['archived'],
					'metadata' => [
						'label' => 'Archive',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.archive',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
				[
					'name' => 'archive_draft',
					'from' => ['draft'],
					'to' => ['archived'],
					'metadata' => [
						'label' => 'Archive draft',
						'navigation' => 'forward',
						'actionKey' => 'core.content_publishing.archive',
						'guardKeys' => ['core.content_publishing.publish'],
					],
				],
			],
			'initialPlaces' => ['draft'],
			'finalPlaces' => ['archived'],
			'metadata' => [
				'label' => 'Direct Publish (No Review)',
				'mode' => 'durable',
				'policyKey' => self::POLICY_KEY,
				'contentPublishing' => true,
			],
		];
	}
}
