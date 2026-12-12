<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Workflow;

use iikiti\CMS\Workflow\Definition\WorkflowDefinitionData;
use iikiti\CMS\Workflow\Definition\WorkflowDefinitionProviderInterface;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

/**
 * Registers the durable `content-staleness-review` workflow definition so
 * overdue content review items surface natively in the Workflow Task Inbox.
 */
final class ContentStalenessWorkflowProvider implements WorkflowDefinitionProviderInterface
{
	public const WORKFLOW_KEY = 'content-staleness-review';

	#[\Override]
	public function getOwnerKey(): string
	{
		return ContentHealthSettings::PLUGIN_SLUG;
	}

	#[\Override]
	public function getSourceVersion(): string
	{
		return '1.0.0';
	}

	#[\Override]
	public function getDefinitions(): iterable
	{
		yield new WorkflowDefinitionData(
			key: self::WORKFLOW_KEY,
			name: 'Content Staleness Review',
			graph: [
				'type' => 'workflow',
				'places' => [
					[
						'id' => 'pending_review',
						'metadata' => [
							'label' => 'Pending Content Review',
							'humanTask' => [
								'assignmentKey' => ContentStalenessTaskAssignmentResolver::KEY,
								'label' => 'Review stale content',
							],
							'form' => [
								'fields' => [
									[
										'name' => 'reviewNotes',
										'type' => 'textarea',
										'label' => 'Review notes (optional)',
										'required' => false,
									],
									[
										'name' => 'nextCadenceDays',
										'type' => 'number',
										'label' => 'Next review cadence override in days (optional)',
										'required' => false,
									],
								],
							],
						],
					],
					['id' => 'reviewed_current', 'metadata' => ['label' => 'Confirmed Current']],
					['id' => 'update_requested', 'metadata' => ['label' => 'Flagged for Update']],
					['id' => 'archived', 'metadata' => ['label' => 'Archived']],
				],
				'transitions' => [
					[
						'name' => 'confirm_current',
						'from' => ['pending_review'],
						'to' => ['reviewed_current'],
						'metadata' => [
							'label' => 'Confirm Still Current',
							'actionKey' => ConfirmContentCurrentAction::KEY,
						],
					],
					[
						'name' => 'request_update',
						'from' => ['pending_review'],
						'to' => ['update_requested'],
						'metadata' => [
							'label' => 'Flag for Update',
							'actionKey' => FlagContentForUpdateAction::KEY,
						],
					],
					[
						'name' => 'archive_content',
						'from' => ['pending_review'],
						'to' => ['archived'],
						'metadata' => [
							'label' => 'Archive Content',
							'actionKey' => ArchiveStaleContentAction::KEY,
						],
					],
				],
				'initialPlaces' => ['pending_review'],
				'finalPlaces' => ['reviewed_current', 'update_requested', 'archived'],
				'metadata' => [
					'mode' => 'durable',
					'policyKey' => ContentStalenessReviewPolicy::KEY,
				],
			],
			policyKey: ContentStalenessReviewPolicy::KEY,
		);
	}
}
