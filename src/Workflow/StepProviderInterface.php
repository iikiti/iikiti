<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Interface for step providers that can provide workflow steps based on context.
 */
#[AutoconfigureTag('workflow.step_provider')]
interface StepProviderInterface
{
	/**
	 * Returns the name of the workflow this provider supports.
	 */
	public function getWorkflowName(): string;

	/**
	 * Checks if this provider supports the given context.
	 *
	 * @param mixed $context The workflow context to check
	 */
	public function supports(mixed $context): bool;

	/**
	 * Provides steps for the given workflow and context.
	 *
	 * @param WorkflowInterface $workflow The workflow instance
	 * @param mixed             $context  The workflow context
	 *
	 * @return WorkflowStepInterface[] Array of workflow steps
	 */
	public function provideSteps(WorkflowInterface $workflow, mixed $context): array;
}
