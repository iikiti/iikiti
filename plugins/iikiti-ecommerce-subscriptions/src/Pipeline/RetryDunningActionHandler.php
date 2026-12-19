<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;

final readonly class RetryDunningActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private SubscriptionDunningService $dunningService,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		$subscriptionId = isset($context->inputs['subscription_id']) ? (int) $context->inputs['subscription_id'] : 0;
		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || $subscriptionId <= 0 || !$this->activationChecker->isActiveForSite(EcommerceSubscriptionsBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::continue(['subscription_id' => $subscriptionId, 'action' => 'skipped_inactive', 'state' => '']);
		}

		$outcome = $this->dunningService->attemptRetry($siteId, $subscriptionId, SubscriptionDunningAttempt::SOURCE_MANUAL);

		return PipelineNodeResult::continue([
			'subscription_id' => $subscriptionId,
			'action' => $outcome->action,
			'state' => $outcome->state,
		]);
	}
}
