<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommercePayments\Entity\PaymentWebhookEvent;
use iikiti\Extension\EcommercePayments\Message\ProcessPaymentWebhookMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ProcessPaymentWebhookHandler
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function __invoke(ProcessPaymentWebhookMessage $message): void
	{
		/** @var PaymentWebhookEvent|null $event */
		$event = $this->entityManager->getRepository(PaymentWebhookEvent::class)->findOneBy([
			'siteId' => $message->siteId,
			'gatewayCode' => $message->gatewayCode,
			'externalEventId' => $message->externalEventId,
		]);
		if (null === $event || 'processed' === $event->getStatus()) {
			return;
		}

		$event->markProcessed();
		$this->entityManager->flush();
	}
}
