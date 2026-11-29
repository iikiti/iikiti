<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Workflow;

use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Selects the active save workflow. Core default: `draft`
 * ({@see DraftPublishWorkflow}). Plugins register alternatives via the
 * `iikiti.cms.save_workflow` tag. Every returned workflow is wrapped in
 * {@see RecordingSaveWorkflow}, so content history cannot be bypassed.
 */
final class SaveWorkflowRegistry
{
	/** @var array<int,SaveWorkflowInterface> */
	private array $decorated = [];

	/**
	 * @param iterable<SaveWorkflowInterface> $workflows
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.save_workflow')]
		private readonly iterable $workflows = [],
		private readonly ?ContentTargetLock $lock = null,
		private readonly ?RevisionRecorder $recorder = null,
	) {
	}

	public function default(): SaveWorkflowInterface
	{
		foreach ($this->workflows as $workflow) {
			if ('draft' === $workflow->getName()) {
				return $this->decorate($workflow);
			}
		}

		// Fall back to the first registered workflow (there is always >= 1: core).
		foreach ($this->workflows as $workflow) {
			return $this->decorate($workflow);
		}

		throw new \LogicException('No save workflow is registered.');
	}

	private function decorate(SaveWorkflowInterface $workflow): SaveWorkflowInterface
	{
		if (null === $this->lock || null === $this->recorder || $workflow instanceof RecordingSaveWorkflow) {
			return $workflow;
		}

		return $this->decorated[spl_object_id($workflow)] ??= new RecordingSaveWorkflow($workflow, $this->lock, $this->recorder);
	}
}
