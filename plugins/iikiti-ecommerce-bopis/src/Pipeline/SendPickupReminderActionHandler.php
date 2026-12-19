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
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceBopis\Mail\BopisEmailSenderProvider;
use iikiti\Extension\EcommerceBopis\Message\SendPickupEmailMessage;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class SendPickupReminderActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private MessageBusInterface $messageBus,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		$pickupId = isset($context->inputs['pickup_order_id']) ? (int) $context->inputs['pickup_order_id'] : 0;
		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;
		if (!$site instanceof Site || $pickupId <= 0 || !$this->activationChecker->isActiveForSite(EcommerceBopisBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::continue(['sent' => false]);
		}

		$pickup = $this->entityManager->find(PickupOrder::class, $pickupId);
		if (!$pickup instanceof PickupOrder || $pickup->getSiteId() !== $siteId || PickupOrder::STATE_READY_FOR_PICKUP !== $pickup->getState()) {
			return PipelineNodeResult::continue(['sent' => false]);
		}

		$this->messageBus->dispatch(new SendPickupEmailMessage(
			siteId: $siteId,
			senderKey: BopisEmailSenderProvider::PICKUP_READY,
			recipientEmail: $pickup->getPickupPersonEmail(),
			context: [
				'order_number' => $pickup->getOrderNumber(),
				'expires_at' => $pickup->getExpiresAt()?->format(\DateTimeInterface::ATOM) ?? '',
			],
		));

		return PipelineNodeResult::continue(['sent' => true]);
	}
}
