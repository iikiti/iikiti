<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Workflow;

use iikiti\CMS\Entity\Object\ContentRelease;

/**
 * Builds the built-in durable workflow graph for Coordinated Content Releases
 * (`content_release`):
 * draft -> in_review -> approved -> scheduled -> published -> rolled_back / archived.
 */
final class ContentReleaseGraphFactory
{
	public const WORKFLOW_KEY = 'content_release';

	/** @return array<string, mixed> */
	public static function graph(): array
	{
		return [
			'type' => 'workflow',
			'places' => [
				[
					'id' => ContentRelease::STATUS_DRAFT,
					'metadata' => ['label' => 'Draft'],
				],
				[
					'id' => ContentRelease::STATUS_IN_REVIEW,
					'metadata' => [
						'label' => 'In Review',
						'humanTask' => [
							'roleKey' => 'ROLE_EDITOR',
							'label' => 'Review content release bundle',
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
					],
				],
				[
					'id' => ContentRelease::STATUS_APPROVED,
					'metadata' => ['label' => 'Approved'],
				],
				[
					'id' => ContentRelease::STATUS_SCHEDULED,
					'metadata' => ['label' => 'Scheduled'],
				],
				[
					'id' => ContentRelease::STATUS_PUBLISHED,
					'metadata' => ['label' => 'Published', 'liveState' => true],
				],
				[
					'id' => ContentRelease::STATUS_ROLLED_BACK,
					'metadata' => ['label' => 'Rolled Back'],
				],
				[
					'id' => ContentRelease::STATUS_CANCELLED,
					'metadata' => ['label' => 'Cancelled'],
				],
				[
					'id' => ContentRelease::STATUS_ARCHIVED,
					'metadata' => ['label' => 'Archived'],
				],
			],
			'initial_marking' => [ContentRelease::STATUS_DRAFT],
			'transitions' => [
				[
					'name' => 'submit_for_review',
					'from' => [ContentRelease::STATUS_DRAFT],
					'to' => [ContentRelease::STATUS_IN_REVIEW],
					'metadata' => ['label' => 'Submit for Review'],
				],
				[
					'name' => 'request_changes',
					'from' => [ContentRelease::STATUS_IN_REVIEW],
					'to' => [ContentRelease::STATUS_DRAFT],
					'metadata' => ['label' => 'Request Changes'],
				],
				[
					'name' => 'return_to_draft',
					'from' => [ContentRelease::STATUS_IN_REVIEW, ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED],
					'to' => [ContentRelease::STATUS_DRAFT],
					'metadata' => ['label' => 'Return to Draft'],
				],
				[
					'name' => 'approve',
					'from' => [ContentRelease::STATUS_IN_REVIEW],
					'to' => [ContentRelease::STATUS_APPROVED],
					'guards' => [ContentReleaseDifferentApproverGuardPolicy::KEY],
					'metadata' => ['label' => 'Approve Release'],
				],
				[
					'name' => 'schedule',
					'from' => [ContentRelease::STATUS_APPROVED],
					'to' => [ContentRelease::STATUS_SCHEDULED],
					'metadata' => ['label' => 'Schedule Release'],
				],
				[
					'name' => 'reschedule',
					'from' => [ContentRelease::STATUS_SCHEDULED],
					'to' => [ContentRelease::STATUS_SCHEDULED],
					'metadata' => ['label' => 'Reschedule Release'],
				],
				[
					'name' => 'cancel_schedule',
					'from' => [ContentRelease::STATUS_SCHEDULED],
					'to' => [ContentRelease::STATUS_APPROVED],
					'metadata' => ['label' => 'Cancel Schedule'],
				],
				[
					'name' => 'publish_now',
					'from' => [ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED],
					'to' => [ContentRelease::STATUS_PUBLISHED],
					'metadata' => ['label' => 'Publish Now'],
				],
				[
					'name' => 'publish_scheduled',
					'from' => [ContentRelease::STATUS_SCHEDULED],
					'to' => [ContentRelease::STATUS_PUBLISHED],
					'metadata' => ['label' => 'Publish Scheduled'],
				],
				[
					'name' => 'rollback',
					'from' => [ContentRelease::STATUS_PUBLISHED],
					'to' => [ContentRelease::STATUS_ROLLED_BACK],
					'metadata' => ['label' => 'Rollback Release'],
				],
				[
					'name' => 'cancel',
					'from' => [ContentRelease::STATUS_DRAFT, ContentRelease::STATUS_IN_REVIEW, ContentRelease::STATUS_APPROVED, ContentRelease::STATUS_SCHEDULED],
					'to' => [ContentRelease::STATUS_CANCELLED],
					'metadata' => ['label' => 'Cancel Release'],
				],
				[
					'name' => 'archive',
					'from' => [ContentRelease::STATUS_PUBLISHED, ContentRelease::STATUS_ROLLED_BACK, ContentRelease::STATUS_CANCELLED],
					'to' => [ContentRelease::STATUS_ARCHIVED],
					'metadata' => ['label' => 'Archive Release'],
				],
			],
		];
	}
}
