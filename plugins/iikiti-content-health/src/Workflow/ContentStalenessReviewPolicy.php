<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Workflow;

use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;

/**
 * Allows system workers (`actor === null`) to start `content-staleness-review`
 * instances, while requiring an authenticated site editor/admin for human
 * review transitions.
 */
final readonly class ContentStalenessReviewPolicy implements WorkflowPolicyInterface
{
	public const KEY = 'content_health.staleness_review_policy';

	public function __construct(
		private WorkflowAccessPolicy $accessPolicy,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if (null === $context->transition) {
			return null === $context->actor;
		}
		if (null === $context->actor) {
			return false;
		}
		if ($this->accessPolicy->isGlobalAdmin($context->actor)) {
			return true;
		}
		if (null !== $context->site) {
			return $this->accessPolicy->canActAsSiteRole($context->actor, $context->site, 'ROLE_EDITOR');
		}

		return false;
	}
}
