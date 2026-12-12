<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\EventSubscriber;

use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use iikiti\Extension\EcommerceSubscriptions\Mail\EcommerceSubscriptionsEmailSenderProvider;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mime\Address;

final readonly class SubscriptionEmailSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EmailSenderInterface $emailSender,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			SubscriptionLifecycleEvent::class => 'onLifecycleEvent',
		];
	}

	public function onLifecycleEvent(SubscriptionLifecycleEvent $event): void
	{
		$email = trim($event->customerEmail);
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return;
		}

		$senderKey = match ($event->eventType) {
			SubscriptionLifecycleEvent::EVENT_STARTED => EcommerceSubscriptionsEmailSenderProvider::STARTED,
			SubscriptionLifecycleEvent::EVENT_RENEWED => EcommerceSubscriptionsEmailSenderProvider::RENEWED,
			SubscriptionLifecycleEvent::EVENT_RENEWAL_FAILED => EcommerceSubscriptionsEmailSenderProvider::RENEWAL_FAILED,
			SubscriptionLifecycleEvent::EVENT_CANCELLED => EcommerceSubscriptionsEmailSenderProvider::CANCELLED,
			default => null,
		};
		if (null === $senderKey) {
			return;
		}

		$this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $event->siteId,
			recipients: [new Address($email)],
			context: ['subscriptionId' => $event->subscriptionId] + $event->context,
			deliveryMode: DeliveryMode::Auto,
		));
	}
}
