<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Workflow;

use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;

/**
 * Separation-of-duties guard for Coordinated Content Releases: blocks approval
 * by the same user who submitted the release for review (unless global admin
 * explicitly bypasses when no separate submitter is recorded).
 */
final class ContentReleaseDifferentApproverGuardPolicy implements WorkflowPolicyInterface
{
	public const KEY = 'core.content_release.different_approver';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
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
