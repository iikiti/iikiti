<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommercePayments\Entity\PaymentWebhookEvent;
use iikiti\Extension\EcommercePayments\Event\PaymentWebhookReceivedEvent;
use iikiti\Extension\EcommercePayments\Message\ProcessPaymentWebhookMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsMessageHandler]
final class ProcessPaymentWebhookHandler
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
		private readonly ?PublishedContentContext $publishedContext = null,
	) {
	}

	public function __invoke(ProcessPaymentWebhookMessage $message): void
	{
		$site = $this->entityManager->find(Site::class, $message->siteId);
		if ($site instanceof Site) {
			SiteRegistry::pushSite($site);
		}

		try {
			$run = function () use ($message): void {
				/** @var PaymentWebhookEvent|null $event */
				$event = $this->entityManager->getRepository(PaymentWebhookEvent::class)->findOneBy([
					'siteId' => $message->siteId,
					'gatewayCode' => $message->gatewayCode,
					'externalEventId' => $message->externalEventId,
				]);
				if (null === $event || 'processed' === $event->getStatus()) {
					return;
				}

				$this->eventDispatcher?->dispatch(new PaymentWebhookReceivedEvent(
					siteId: $event->getSiteId(),
					gatewayCode: $event->getGatewayCode(),
					externalEventId: $event->getExternalEventId(),
					eventType: $event->getEventType(),
					summary: $event->getSummary(),
				));

				$event->markProcessed();
				$this->entityManager->flush();
			};

			if (null !== $this->publishedContext) {
				$this->publishedContext->runLiveOnly($run);
			} else {
				$run();
			}
		} finally {
			if ($site instanceof Site) {
				SiteRegistry::popSite();
			}
		}
	}
}
