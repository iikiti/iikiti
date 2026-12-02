<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Workflow;

use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentProposalManager;

final class ApplyAndPublishEnrichmentAction implements WorkflowTransitionActionInterface
{
	public const KEY = 'dam_enrichment.apply_and_publish';

	public function __construct(
		private readonly DamEnrichmentProposalManager $proposalManager,
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function execute(WorkflowActionContext $context): void
	{
		$notes = $context->instance->getContext()['reviewNotes'] ?? null;
		$this->proposalManager->applyProposalFromWorkflow(
			$context->instance,
			$context->actor,
			publish: true,
			reviewNotes: is_string($notes) && '' !== trim($notes) ? trim($notes) : null,
		);
	}
}
