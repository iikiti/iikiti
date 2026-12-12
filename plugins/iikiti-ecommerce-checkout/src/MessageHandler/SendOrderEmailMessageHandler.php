<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Mail\EcommerceCheckoutEmailSenderProvider;
use iikiti\Extension\EcommerceCheckout\Message\SendOrderEmailMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendOrderEmailMessageHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private EmailSenderInterface $emailSender,
	) {
	}

	public function __invoke(SendOrderEmailMessage $message): void
	{
		$order = $this->entityManager->find(Order::class, $message->orderId);
		if (!$order instanceof Order || $order->getSiteId() !== $message->siteId) {
			return;
		}

		$email = trim($order->getCustomerEmail());
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return;
		}

		$senderKey = match ($message->templateKey) {
			'order_confirmation' => EcommerceCheckoutEmailSenderProvider::ORDER_CONFIRMATION,
			'order_shipped' => EcommerceCheckoutEmailSenderProvider::ORDER_SHIPPED,
			'order_refunded' => EcommerceCheckoutEmailSenderProvider::ORDER_REFUNDED,
			default => null,
		};
		if (null === $senderKey) {
			return;
		}

		$total = $order->getTotal();
		$totalFormatted = sprintf('%s %.2f', $total->currencyCode, $total->amountMinor / 100);

		$this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $message->siteId,
			recipients: [new Address($email)],
			context: [
				'orderNumber' => $order->getOrderNumber(),
				'totalFormatted' => $totalFormatted,
				'orderState' => $order->getState(),
			],
			idempotencyKey: sprintf('order:%d:%s', $message->orderId, $message->templateKey),
			deliveryMode: DeliveryMode::Sync,
		));
	}
}
