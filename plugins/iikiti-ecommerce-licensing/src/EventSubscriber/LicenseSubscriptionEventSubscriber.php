<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Service\LicenseIssuanceService;
use iikiti\Extension\EcommerceLicensing\Service\LicenseLifecycleService;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Soft-wired subscriber reacting to iikiti-ecommerce-subscriptions lifecycle events
 * when both plugins are active for the site.
 */
final readonly class LicenseSubscriptionEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private LicenseIssuanceService $issuanceService,
		private LicenseLifecycleService $lifecycleService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			SubscriptionLifecycleEvent::class => 'onSubscriptionLifecycle',
		];
	}

	public function onSubscriptionLifecycle(SubscriptionLifecycleEvent $event): void
	{
		$site = $event->siteId > 0 ? $this->entityManager->find(Site::class, $event->siteId) : null;
		if (
			!$site instanceof Site ||
			!$this->activationChecker->isActiveForSite(EcommerceLicensingBundle::PLUGIN_SLUG, $site) ||
			!$this->activationChecker->isActiveForSite('iikiti-ecommerce-subscriptions', $site)
		) {
			return;
		}

		if (SubscriptionLifecycleEvent::EVENT_STARTED === $event->eventType) {
			$this->handleStarted($event);

			return;
		}

		/** @var list<License> $licenses */
		$licenses = $this->entityManager->getRepository(License::class)->findBy([
			'siteId' => $event->siteId,
			'subscriptionId' => $event->subscriptionId,
		]);
		if ([] === $licenses) {
			return;
		}

		$newPeriodEnd = $this->parseDate($event->context['currentPeriodEnd'] ?? null);

		foreach ($licenses as $license) {
			$licenseId = $license->getId();
			if (null === $licenseId) {
				continue;
			}

			try {
				match ($event->eventType) {
					SubscriptionLifecycleEvent::EVENT_RENEWED,
					SubscriptionLifecycleEvent::EVENT_RECOVERED => $this->lifecycleService->reactivate($event->siteId, $licenseId, $newPeriodEnd, 'system'),
					SubscriptionLifecycleEvent::EVENT_SUSPENDED => $this->lifecycleService->suspend($event->siteId, $licenseId, 'subscription_suspended', 'system'),
					SubscriptionLifecycleEvent::EVENT_EXPIRED => $this->lifecycleService->expire($event->siteId, $licenseId, 'system'),
					SubscriptionLifecycleEvent::EVENT_CANCELLED => $this->lifecycleService->revoke($event->siteId, $licenseId, 'subscription_cancelled', 'system'),
					default => null,
				};
			} catch (\DomainException) {
				// Ignore invalid transitions for already-terminal licenses.
			}
		}
	}

	private function handleStarted(SubscriptionLifecycleEvent $event): void
	{
		$planId = isset($event->context['planId']) && is_numeric($event->context['planId']) ?
			(int) $event->context['planId'] :
			0;
		if ($planId <= 0) {
			return;
		}

		$existing = $this->entityManager->getRepository(License::class)->findOneBy([
			'siteId' => $event->siteId,
			'subscriptionId' => $event->subscriptionId,
		]);
		if ($existing instanceof License) {
			return;
		}

		$policy = $this->entityManager->getRepository(LicensePolicy::class)->findOneBy([
			'siteId' => $event->siteId,
			'subscriptionPlanId' => $planId,
			'enabled' => true,
		]);
		if (!$policy instanceof LicensePolicy || null === $policy->getId()) {
			return;
		}

		$userId = isset($event->context['userId']) && is_numeric($event->context['userId']) ?
			(int) $event->context['userId'] :
			null;
		$periodEnd = $this->parseDate($event->context['currentPeriodEnd'] ?? null);

		$this->issuanceService->issueManual(
			siteId: $event->siteId,
			policyId: $policy->getId(),
			customerEmail: $event->customerEmail,
			userId: $userId,
			subscriptionId: $event->subscriptionId,
			expiresAtOverride: $periodEnd,
			actorType: 'system',
		);
	}

	private function parseDate(mixed $value): ?\DateTimeImmutable
	{
		if ($value instanceof \DateTimeImmutable) {
			return $value;
		}
		if (is_string($value) && '' !== trim($value)) {
			try {
				return new \DateTimeImmutable($value);
			} catch (\Throwable) {
				return null;
			}
		}

		return null;
	}
}
