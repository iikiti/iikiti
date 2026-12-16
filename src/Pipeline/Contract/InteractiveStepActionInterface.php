<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

interface InteractiveStepActionInterface extends PipelineActionHandlerInterface
{
	/**
	 * Called when resuming a suspended interactive step with user submission data.
	 *
	 * @param array<string, mixed> $submission
	 */
	public function handleSubmission(PipelineNodeContext $context, array $submission): PipelineNodeResult;

	/**
	 * Optional post-commit hook invoked only after the step transition is accepted
	 * (e.g., consuming single-use MFA backup codes).
	 */
	public function onStepCommitted(PipelineNodeContext $context, PipelineNodeResult $result): void;
}
