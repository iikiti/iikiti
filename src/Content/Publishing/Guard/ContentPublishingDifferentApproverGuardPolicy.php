<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Guard;

use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;

/**
 * Optional separation-of-duties guard: blocks approval/publishing by the same
 * user who submitted the content for review.
 */
final class ContentPublishingDifferentApproverGuardPolicy implements WorkflowPolicyInterface
{
	#[\Override]
	public function getKey(): string
	{
		return 'core.content_publishing.different_approver';
	}

	#[\Override]
	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if (null === $context->actor) {
			return false;
		}

		$submitterId = $context->workflowContext['submitted_by_user_id'] ?? null;
		if (null === $submitterId) {
			return true;
		}

		return (string) $submitterId !== (string) $context->actor->getId();
	}
}
