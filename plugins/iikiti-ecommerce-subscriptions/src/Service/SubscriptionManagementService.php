<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionInvoiceCycle;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Self-service customer subscription lifecycle management.
 */
final readonly class SubscriptionManagementService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		#[Autowire(service: 'state_machine.ecommerce_subscription')]
		private WorkflowInterface $workflow,
		private SubscriptionProrationService $prorationService,
		private SubscriptionEntitlementService $entitlementService,
		private AuditRecorder $auditRecorder,
		private EventDispatcherInterface $eventDispatcher,
		private ?SubscriptionCardUpdateTokenService $cardUpdateTokenService = null,
	) {
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listForUser(int $siteId, int $userId): array
	{
		$subs = $this->entityManager->getRepository(Subscription::class)->findBy(
			['siteId' => $siteId, 'userId' => $userId],
			['id' => 'DESC'],
		);
		if ([] === $subs) {
			return [];
		}

		$planIds = array_values(array_unique(array_map(static fn (Subscription $s): int => $s->getPlanId(), $subs)));
		$plansById = [];
		foreach ($this->entityManager->getRepository(SubscriptionPlan::class)->findBy(['id' => $planIds]) as $plan) {
			if (null !== $plan->getId()) {
				$plansById[$plan->getId()] = $plan;
			}
		}

		return array_map(
			fn (Subscription $s): array => $this->serializeSubscription($s, $plansById[$s->getPlanId()] ?? null),
			$subs,
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getDetailForUser(int $siteId, int $userId, int $subscriptionId): ?array
	{
		$sub = $this->findOwned($siteId, $userId, $subscriptionId);
		if (null === $sub) {
			return null;
		}

		$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
		$cycles = $this->entityManager->getRepository(SubscriptionInvoiceCycle::class)->findBy(
			['subscriptionId' => $subscriptionId],
			['id' => 'DESC'],
			12,
		);

		$data = $this->serializeSubscription($sub, $plan instanceof SubscriptionPlan ? $plan : null);
		$data['cycles'] = array_map(static fn (SubscriptionInvoiceCycle $c): array => [
			'id' => $c->getId(),
			'status' => $c->getStatus(),
		], $cycles);

		return $data;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listAvailablePlans(int $siteId): array
	{
		$plans = $this->entityManager->getRepository(SubscriptionPlan::class)->findBy(
			['siteId' => $siteId, 'enabled' => true],
			['priceMinor' => 'ASC', 'id' => 'ASC'],
		);

		return array_map(fn (SubscriptionPlan $p): array => $this->serializePlan($p), $plans);
	}

	public function pause(int $siteId, int $userId, int $subscriptionId): Subscription
	{
		$sub = $this->findOwned($siteId, $userId, $subscriptionId);
		if (null === $sub) {
			throw new \OutOfBoundsException('Subscription not found.');
		}
		if (!$this->workflow->can($sub, 'pause')) {
			throw new \DomainException('Subscription cannot be paused in its current state.');
		}

		$this->entityManager->wrapInTransaction(function () use ($sub): void {
			$this->workflow->apply($sub, 'pause');
			$this->entityManager->flush();
		});
		if (null !== $sub->getId()) {
			$this->cardUpdateTokenService?->revokeAllForSubscription($siteId, $sub->getId());
		}
		$this->entitlementService->syncUserGroupMemberships($siteId, $userId);
		$this->auditRecorder->record('Customer paused subscription', 'ecom_subscription_transitioned', 'ecommerce_subscription', $sub->getId(), ['transition' => 'pause'], siteId: $siteId);

		return $sub;
	}

	public function resume(int $siteId, int $userId, int $subscriptionId): Subscription
	{
		$sub = $this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $subscriptionId): Subscription {
			$conn = $this->entityManager->getConnection();
			if ($conn->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
				$conn->executeStatement(
					'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
					['lockKey' => sprintf('ecom_sub:%d:%d', $siteId, $subscriptionId)],
				);
			}
			$sub = $this->findOwned($siteId, $userId, $subscriptionId);
			if (null === $sub) {
				throw new \OutOfBoundsException('Subscription not found.');
			}
			if ($this->entityManager->contains($sub)) {
				$this->entityManager->refresh($sub);
			}
			if (!$this->workflow->can($sub, 'resume')) {
				throw new \DomainException('Subscription cannot be resumed in its current state.');
			}
			if (Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus() || null !== $sub->getActiveCycleId()) {
				throw new \DomainException('Payment recovery is required before resuming this subscription.');
			}

			$this->workflow->apply($sub, 'resume');
			$this->entityManager->flush();

			return $sub;
		});
		$this->entitlementService->syncUserGroupMemberships($siteId, $userId);
		$this->auditRecorder->record('Customer resumed subscription', 'ecom_subscription_transitioned', 'ecommerce_subscription', $sub->getId(), ['transition' => 'resume'], siteId: $siteId);

		return $sub;
	}

	public function cancel(int $siteId, int $userId, int $subscriptionId, bool $immediate = false): Subscription
	{
		$sub = $this->findOwned($siteId, $userId, $subscriptionId);
		if (null === $sub) {
			throw new \OutOfBoundsException('Subscription not found.');
		}

		$this->entityManager->wrapInTransaction(function () use ($sub, $immediate): void {
			if ($immediate) {
				if (!$this->workflow->can($sub, 'cancel')) {
					throw new \DomainException('Subscription cannot be cancelled in its current state.');
				}
				$this->workflow->apply($sub, 'cancel');
				$sub->setCancelAtPeriodEnd(false);
				$cycleId = $sub->getActiveCycleId();
				if (null !== $cycleId) {
					$cycle = $this->entityManager->find(SubscriptionInvoiceCycle::class, $cycleId);
					if ($cycle instanceof SubscriptionInvoiceCycle && 'paid' !== $cycle->getStatus()) {
						$cycle->setStatus('cancelled');
					}
				}
				if (Subscription::DUNNING_IN_PROGRESS === $sub->getDunningStatus() || Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus()) {
					$sub->setDunningStatus(Subscription::DUNNING_CANCELLED);
				}
				$sub->setNextRetryAt(null);
				$sub->setGracePeriodEndsAt(null);
				$sub->setActiveCycleId(null);
			} else {
				if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], true)) {
					throw new \DomainException('Only active or trialing subscriptions can be scheduled for period-end cancellation.');
				}
				$sub->setCancelAtPeriodEnd(true);
			}
			$this->entityManager->flush();
		});
		if ($immediate && null !== $sub->getId()) {
			$this->cardUpdateTokenService?->revokeAllForSubscription($siteId, $sub->getId());
		}
		$this->entitlementService->syncUserGroupMemberships($siteId, $userId);
		$this->auditRecorder->record(
			$immediate ? 'Customer cancelled subscription immediately' : 'Customer scheduled subscription cancellation at period end',
			'ecom_subscription_transitioned',
			'ecommerce_subscription',
			$sub->getId(),
			['transition' => 'cancel', 'immediate' => $immediate],
			siteId: $siteId,
		);

		$user = $this->entityManager->getRepository(User::class)->find($userId);
		$email = $user instanceof User ? ($user->getEmails()[0] ?? '') : '';
		if ('' !== $email && null !== $sub->getId()) {
			$this->eventDispatcher->dispatch(new SubscriptionLifecycleEvent(
				$siteId,
				$sub->getId(),
				SubscriptionLifecycleEvent::EVENT_CANCELLED,
				$email,
				['immediate' => $immediate],
			));
		}

		return $sub;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function previewPlanChange(int $siteId, int $userId, int $subscriptionId, int $targetPlanId): array
	{
		[$sub, $currentPlan, $targetPlan] = $this->resolvePlanChange($siteId, $userId, $subscriptionId, $targetPlanId);

		$now = new \DateTimeImmutable();
		$proration = $this->prorationService->calculateProration(
			new Money($currentPlan->getPriceMinor(), $currentPlan->getCurrencyCode()),
			new Money($targetPlan->getPriceMinor(), $targetPlan->getCurrencyCode()),
			$sub->getCurrentPeriodStart(),
			$sub->getCurrentPeriodEnd(),
			$now,
		);

		return [
			'subscriptionId' => $sub->getId(),
			'currentPlanId' => $currentPlan->getId(),
			'targetPlanId' => $targetPlan->getId(),
			'prorationMinor' => $proration->amountMinor,
			'currencyCode' => $proration->currencyCode,
			'effectiveAt' => $now->format(\DateTimeInterface::ATOM),
		];
	}

	public function changePlan(int $siteId, int $userId, int $subscriptionId, int $targetPlanId): Subscription
	{
		[$sub, $currentPlan, $targetPlan] = $this->resolvePlanChange($siteId, $userId, $subscriptionId, $targetPlanId);

		$now = new \DateTimeImmutable();
		$proration = $this->prorationService->calculateProration(
			new Money($currentPlan->getPriceMinor(), $currentPlan->getCurrencyCode()),
			new Money($targetPlan->getPriceMinor(), $targetPlan->getCurrencyCode()),
			$sub->getCurrentPeriodStart(),
			$sub->getCurrentPeriodEnd(),
			$now,
		);
		if ($proration->amountMinor > 0 || $targetPlan->getPriceMinor() > $currentPlan->getPriceMinor()) {
			throw new \DomainException('Upgrading to a higher-priced plan requires payment settlement before activation.');
		}

		$this->entityManager->wrapInTransaction(function () use ($sub, $targetPlan): void {
			$sub->setPlanId((int) $targetPlan->getId());
			$sub->setCancelAtPeriodEnd(false);
			$this->entityManager->flush();
		});
		$this->entitlementService->syncUserGroupMemberships($siteId, $userId);
		$this->auditRecorder->record(
			sprintf('Customer changed subscription plan from #%d to #%d', (int) $currentPlan->getId(), (int) $targetPlan->getId()),
			'ecom_subscription_plan_changed',
			'ecommerce_subscription',
			$sub->getId(),
			['from_plan_id' => $currentPlan->getId(), 'to_plan_id' => $targetPlan->getId()],
			siteId: $siteId,
		);

		return $sub;
	}

	/**
	 * @return array{0: Subscription, 1: SubscriptionPlan, 2: SubscriptionPlan}
	 */
	private function resolvePlanChange(int $siteId, int $userId, int $subscriptionId, int $targetPlanId): array
	{
		$sub = $this->findOwned($siteId, $userId, $subscriptionId);
		if (null === $sub) {
			throw new \OutOfBoundsException('Subscription not found.');
		}
		if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], true)) {
			throw new \DomainException('Plan changes are only allowed on active or trialing subscriptions.');
		}
		if ($sub->getCurrentPeriodEnd() < new \DateTimeImmutable()) {
			throw new \DomainException('Subscription billing period has already ended.');
		}

		$currentPlan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
		$targetPlan = $this->entityManager->getRepository(SubscriptionPlan::class)->findOneBy([
			'id' => $targetPlanId,
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (!$currentPlan instanceof SubscriptionPlan || !$targetPlan instanceof SubscriptionPlan) {
			throw new \DomainException('Target subscription plan is not available.');
		}
		if ($currentPlan->getId() === $targetPlan->getId()) {
			throw new \DomainException('Subscription is already on the selected plan.');
		}
		if ($currentPlan->getCurrencyCode() !== $targetPlan->getCurrencyCode()) {
			throw new \DomainException('Cannot switch between plans with different currencies.');
		}
		if ($currentPlan->getIntervalUnit() !== $targetPlan->getIntervalUnit() || $currentPlan->getIntervalCount() !== $targetPlan->getIntervalCount()) {
			throw new \DomainException('Cannot switch between plans with different billing intervals.');
		}

		return [$sub, $currentPlan, $targetPlan];
	}

	private function findOwned(int $siteId, int $userId, int $subscriptionId): ?Subscription
	{
		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'id' => $subscriptionId,
			'siteId' => $siteId,
			'userId' => $userId,
		]);

		return $sub instanceof Subscription ? $sub : null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function serializeSubscription(Subscription $sub, ?SubscriptionPlan $plan): array
	{
		$isExhaustedPaused = Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus();
		$canResume = $this->workflow->can($sub, 'resume') && !$isExhaustedPaused && null === $sub->getActiveCycleId();
		$canUpdatePayment = in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING, Subscription::STATE_PAST_DUE], true) || $isExhaustedPaused;
		$canRetryPayment = Subscription::STATE_PAST_DUE === $sub->getState() || $isExhaustedPaused;

		return [
			'id' => $sub->getId(),
			'planId' => $sub->getPlanId(),
			'state' => $sub->getState(),
			'cancelAtPeriodEnd' => $sub->isCancelAtPeriodEnd(),
			'currentPeriodStart' => $sub->getCurrentPeriodStart()->format(\DateTimeInterface::ATOM),
			'currentPeriodEnd' => $sub->getCurrentPeriodEnd()->format(\DateTimeInterface::ATOM),
			'dunningStatus' => $sub->getDunningStatus(),
			'dunningAttemptCount' => $sub->getDunningAttemptCount(),
			'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $sub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'lastFailureCode' => $sub->getLastFailureCode(),
			'plan' => null !== $plan ? $this->serializePlan($plan) : null,
			'allowedActions' => [
				'pause' => $this->workflow->can($sub, 'pause'),
				'resume' => $canResume,
				'cancel' => $this->workflow->can($sub, 'cancel'),
				'changePlan' => in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], true),
				'updatePayment' => $canUpdatePayment,
				'retryPayment' => $canRetryPayment,
			],
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function serializePlan(SubscriptionPlan $plan): array
	{
		return [
			'id' => $plan->getId(),
			'variantId' => $plan->getVariantId(),
			'intervalUnit' => $plan->getIntervalUnit(),
			'intervalCount' => $plan->getIntervalCount(),
			'trialDays' => $plan->getTrialDays(),
			'billingMode' => $plan->getBillingMode(),
			'priceMinor' => $plan->getPriceMinor(),
			'currencyCode' => $plan->getCurrencyCode(),
		];
	}
}
