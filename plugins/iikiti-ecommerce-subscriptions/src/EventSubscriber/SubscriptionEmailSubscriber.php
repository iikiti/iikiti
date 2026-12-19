<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Mail\DefaultEmailSender;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use iikiti\Extension\EcommerceSubscriptions\Mail\EcommerceSubscriptionsEmailSenderProvider;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mime\Address;

final readonly class SubscriptionEmailSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EmailSenderInterface $emailSender,
		private ?EntityManagerInterface $entityManager = null,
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
			SubscriptionLifecycleEvent::EVENT_DUNNING_REMINDER => EcommerceSubscriptionsEmailSenderProvider::DUNNING_REMINDER,
			SubscriptionLifecycleEvent::EVENT_DUNNING_FINAL_WARNING => EcommerceSubscriptionsEmailSenderProvider::DUNNING_FINAL_WARNING,
			SubscriptionLifecycleEvent::EVENT_RECOVERED => EcommerceSubscriptionsEmailSenderProvider::RECOVERED,
			SubscriptionLifecycleEvent::EVENT_SUSPENDED => EcommerceSubscriptionsEmailSenderProvider::SUSPENDED,
			SubscriptionLifecycleEvent::EVENT_EXPIRED => EcommerceSubscriptionsEmailSenderProvider::EXPIRED,
			SubscriptionLifecycleEvent::EVENT_CANCELLED => EcommerceSubscriptionsEmailSenderProvider::CANCELLED,
			default => null,
		};
		if (null === $senderKey) {
			return;
		}

		$context = ['subscriptionId' => $event->subscriptionId] + $event->context;
		$rawToken = is_string($context['cardUpdateToken'] ?? null) ? trim($context['cardUpdateToken']) : '';
		$rawSubjectOverride = is_string($context['subjectOverride'] ?? null) ? trim($context['subjectOverride']) : '';
		unset($context['cardUpdateToken'], $context['subjectOverride']);

		if ('' !== $rawToken) {
			$context['cardUpdateUrl'] = $this->buildCardUpdateUrl($event->siteId, $rawToken);
		} else {
			$context['cardUpdateUrl'] = '';
		}

		// Interpolate step subjectOverride here because HubEmailSender and DefaultEmailSender
		// intentionally skip interpolation when subjectOverride is non-null.
		// Security invariant: never expose tokenized cardUpdateUrl in email subject lines.
		$subjectOverride = null;
		if ('' !== $rawSubjectOverride) {
			$subjectContext = $context;
			unset($subjectContext['cardUpdateUrl']);
			$interpolated = DefaultEmailSender::interpolateSubject($rawSubjectOverride, $subjectContext);
			$subjectOverride = DefaultEmailSender::sanitizeSubject($interpolated);
		}

		$cycleId = (int) ($context['cycleId'] ?? 0);
		$attemptNumber = (int) ($context['attemptNumber'] ?? 0);
		$idempotencyKey = in_array($event->eventType, [
			SubscriptionLifecycleEvent::EVENT_RENEWAL_FAILED,
			SubscriptionLifecycleEvent::EVENT_DUNNING_REMINDER,
			SubscriptionLifecycleEvent::EVENT_DUNNING_FINAL_WARNING,
			SubscriptionLifecycleEvent::EVENT_RECOVERED,
			SubscriptionLifecycleEvent::EVENT_SUSPENDED,
			SubscriptionLifecycleEvent::EVENT_EXPIRED,
		], true) ?
			sprintf('sub_dunning:%d:cycle:%d:step:%d:%s', $event->subscriptionId, $cycleId, $attemptNumber, $senderKey) :
			null;

		// Security invariant: never pass tokenized cardUpdateUrl in `links` and keep
		// trackingBaseUrl empty so HubEmailSender never persists or click-rewrites recovery tokens.
		$this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $event->siteId,
			recipients: [new Address($email)],
			context: $context,
			idempotencyKey: $idempotencyKey,
			deliveryMode: DeliveryMode::Auto,
			subjectOverride: $subjectOverride,
			links: null,
			trackingBaseUrl: '',
		));
	}

	private function buildCardUpdateUrl(int $siteId, #[\SensitiveParameter] string $rawToken): string
	{
		$baseUrl = $this->resolveCanonicalBaseUrl($siteId);
		if ('' === $baseUrl) {
			return '';
		}

		return $baseUrl.'/account/subscriptions/update-payment/'.rawurlencode($rawToken);
	}

	private function resolveCanonicalBaseUrl(int $siteId): string
	{
		if (null === $this->entityManager || $siteId <= 0) {
			return '';
		}

		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			return '';
		}

		$domain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		if (!is_string($domain) || '' === trim($domain)) {
			return '';
		}

		$cleanDomain = trim($domain);
		$candidate = str_starts_with($cleanDomain, 'https://') ? $cleanDomain : 'https://'.$cleanDomain;
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($candidate, ['https'], allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $parsed) {
			return '';
		}
		$host = $parsed->getAsciiHost();
		if (null === $host || '' === $host) {
			return '';
		}
		$port = $parsed->getPort();

		return null !== $port ? sprintf('https://%s:%d', $host, $port) : sprintf('https://%s', $host);
	}
}
