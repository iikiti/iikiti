<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Message\ProcessShippingWebhookMessage;
use iikiti\Extension\EcommerceShippingCarriers\Service\TrackingSyncService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessShippingWebhookHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private TrackingSyncService $trackingSyncService,
	) {
	}

	public function __invoke(ProcessShippingWebhookMessage $message): void
	{
		$event = $this->entityManager->getRepository(ShippingTrackingEvent::class)->findOneBy([
			'siteId' => $message->siteId,
			'carrierCode' => strtolower(trim($message->carrierCode)),
			'externalEventId' => trim($message->externalEventId),
		]);
		if (!$event instanceof ShippingTrackingEvent) {
			return;
		}

		$this->trackingSyncService->syncEvent($event);
	}
}
