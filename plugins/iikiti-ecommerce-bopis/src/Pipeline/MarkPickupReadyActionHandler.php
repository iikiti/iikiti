<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;
use iikiti\Extension\EcommerceBopis\Service\PickupLifecycleService;

final readonly class MarkPickupReadyActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private PickupLifecycleService $pickupLifecycleService,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		$pickupId = isset($context->inputs['pickup_order_id']) ? (int) $context->inputs['pickup_order_id'] : 0;
		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || $pickupId <= 0 || !$this->activationChecker->isActiveForSite(EcommerceBopisBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::stopSilently(['reason' => 'skipped_inactive_or_missing']);
		}

		$pickup = $this->pickupLifecycleService->markReady($siteId, $pickupId);

		return PipelineNodeResult::continue([
			'state' => $pickup->getState(),
			'expires_at' => $pickup->getExpiresAt()?->format(\DateTimeInterface::ATOM) ?? '',
		]);
	}
}
