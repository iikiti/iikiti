<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Workflow;

use iikiti\CMS\Workflow\Definition\WorkflowDefinitionData;
use iikiti\CMS\Workflow\Definition\WorkflowDefinitionProviderInterface;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;

/**
 * Registers the durable `dam-enrichment-review` workflow definition used to
 * route staged AI DAM enrichment proposals through the Workflow Task Inbox.
 */
final class DamEnrichmentWorkflowProvider implements WorkflowDefinitionProviderInterface
{
	public const WORKFLOW_KEY = 'dam-enrichment-review';

	public function getOwnerKey(): string
	{
		return DamEnrichmentConfig::PLUGIN_SLUG;
	}

	public function getSourceVersion(): string
	{
		return '1.0.0';
	}

	public function getDefinitions(): iterable
	{
		yield new WorkflowDefinitionData(
			key: self::WORKFLOW_KEY,
			name: 'AI DAM Enrichment Review',
			graph: [
				'type' => 'workflow',
				'places' => [
					[
						'id' => 'pending_review',
						'metadata' => [
							'label' => 'Pending AI Enrichment Review',
							'humanTask' => [
								'assignmentKey' => DamEnrichmentTaskAssignmentResolver::KEY,
								'label' => 'Review AI DAM Enrichment',
							],
							'form' => [
								'fields' => [
									[
										'name' => 'reviewNotes',
										'type' => 'textarea',
										'label' => 'Review notes (optional)',
										'required' => false,
									],
								],
							],
						],
					],
					[
						'id' => 'approved',
						'metadata' => ['label' => 'Approved'],
					],
					[
						'id' => 'rejected',
						'metadata' => ['label' => 'Rejected'],
					],
				],
				'transitions' => [
					[
						'name' => 'approve',
						'from' => ['pending_review'],
						'to' => ['approved'],
						'metadata' => [
							'label' => 'Approve Enrichment',
							'actionKey' => ApplyEnrichmentProposalAction::KEY,
						],
					],
					[
						'name' => 'approve_and_publish',
						'from' => ['pending_review'],
						'to' => ['approved'],
						'metadata' => [
							'label' => 'Approve & Publish Asset',
							'actionKey' => ApplyAndPublishEnrichmentAction::KEY,
						],
					],
					[
						'name' => 'reject',
						'from' => ['pending_review'],
						'to' => ['rejected'],
						'metadata' => [
							'label' => 'Reject Enrichment',
							'actionKey' => RejectEnrichmentProposalAction::KEY,
						],
					],
				],
				'initialPlaces' => ['pending_review'],
				'finalPlaces' => ['approved', 'rejected'],
				'metadata' => [
					'mode' => 'durable',
					'policyKey' => DamEnrichmentReviewPolicy::KEY,
				],
			],
			policyKey: DamEnrichmentReviewPolicy::KEY,
		);
	}
}
