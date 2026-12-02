<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Workflow;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;

/**
 * Allows system background workers (`actor === null`) to start
 * `dam-enrichment-review` instances, while requiring an authenticated admin who
 * can manage the target asset (`DigitalAssetAccessPolicy::canManageAsset()`)
 * for all human review transitions.
 */
final class DamEnrichmentReviewPolicy implements WorkflowPolicyInterface
{
	public const KEY = 'dam_enrichment.review_policy';

	public function __construct(
		private readonly DigitalAssetAccessPolicy $accessPolicy,
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if (!$context->subject instanceof AbstractDigitalAsset) {
			return false;
		}

		// Initial start() from background processor has no actor and no transition.
		if (null === $context->transition) {
			return null === $context->actor;
		}

		if (null === $context->actor) {
			return false;
		}

		return $this->accessPolicy->canManageAsset($context->actor, $context->subject);
	}
}
