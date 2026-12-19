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
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;

final readonly class ExtendGraceActionHandler implements PipelineActionHandlerInterface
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
		$hours = max(1, min(2160, (int) ($context->inputs['hours'] ?? $context->config['hours'] ?? 72)));
		$reason = is_string($context->inputs['reason'] ?? null) ?
			$context->inputs['reason'] :
			(is_string($context->config['reason'] ?? null) ? $context->config['reason'] : 'Extended by pipeline');

		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || $subscriptionId <= 0 || !$this->activationChecker->isActiveForSite(EcommerceSubscriptionsBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::continue(['subscription_id' => $subscriptionId, 'grace_period_ends_at' => '', 'extended' => false]);
		}

		try {
			$newEnd = new \DateTimeImmutable()->modify(sprintf('+%d hours', $hours));
			$sub = $this->dunningService->extendGracePeriod($siteId, $subscriptionId, $newEnd, $reason);

			return PipelineNodeResult::continue([
				'subscription_id' => $subscriptionId,
				'grace_period_ends_at' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM) ?? '',
				'extended' => true,
			]);
		} catch (\Throwable) {
			return PipelineNodeResult::continue([
				'subscription_id' => $subscriptionId,
				'grace_period_ends_at' => '',
				'extended' => false,
			]);
		}
	}
}
