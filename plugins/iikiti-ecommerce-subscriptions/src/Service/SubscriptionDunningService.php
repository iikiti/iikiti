<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningSchedule;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionInvoiceCycle;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use iikiti\Extension\EcommerceSubscriptions\Mail\EcommerceSubscriptionsEmailSenderProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Orchestrates configurable subscription dunning schedules, smart retry timing,
 * advisory-locked idempotent off-session retries, grace-period preservation,
 * payment recovery, and exhaustion (expire or suspend).
 */
final class SubscriptionDunningService
{
	private const int MAX_ATTEMPTS = 3;
	private const int MAX_GRACE_EXTENSION_DAYS = 90;
	private const int STALE_PENDING_MINUTES = 15;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Autowire(service: 'state_machine.ecommerce_subscription')]
		private readonly WorkflowInterface $workflow,
		private readonly DunningScheduleResolver $scheduleResolver,
		private readonly SmartRetryScheduler $retryScheduler,
		private readonly DeclineClassifier $declineClassifier,
		private readonly SubscriptionPeriodCalculator $periodCalculator,
		private readonly SubscriptionEntitlementService $entitlementService,
		private readonly SubscriptionCardUpdateTokenService $tokenService,
		private readonly PaymentGatewayRegistry $gatewayRegistry,
		private readonly AuditRecorder $auditRecorder,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * Backwards-compatible helper retained for existing callers.
	 */
	public function shouldExpire(Subscription $subscription): bool
	{
		if (null !== $subscription->getGracePeriodEndsAt()) {
			return $subscription->getGracePeriodEndsAt() < new \DateTimeImmutable();
		}

		return $subscription->getDunningAttemptCount() >= self::MAX_ATTEMPTS;
	}

	/**
	 * Executes a single retry attempt for a past_due (or exhausted-paused) subscription.
	 * Uses a short locked transaction to insert a `pending` attempt BEFORE calling the
	 * payment gateway so network I/O never holds DB locks and duplicate retries cannot double-charge.
	 */
	public function attemptRetry(
		int $siteId,
		int $subscriptionId,
		string $source = SubscriptionDunningAttempt::SOURCE_SCHEDULER,
		?string $overrideIdempotencyKey = null,
	): DunningOutcome {
		$run = function () use ($siteId, $subscriptionId, $source, $overrideIdempotencyKey): DunningOutcome {
			$now = new \DateTimeImmutable();

			// Phase 1: lock, check grace exhaustion, check in-flight/duplicate attempts, insert pending row.
			$prep = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $source, $overrideIdempotencyKey, $now): array {
				$this->acquireSubscriptionLock($siteId, $subscriptionId);
				$sub = $this->loadSubscription($siteId, $subscriptionId);
				if (null === $sub) {
					return ['mode' => 'missing'];
				}

				$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
				$plan = $plan instanceof SubscriptionPlan ? $plan : null;
				$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);

				$canRecoverFromPaused = Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus();
				if (Subscription::STATE_PAST_DUE !== $sub->getState() && !$canRecoverFromPaused) {
					return ['mode' => 'not_due', 'sub' => $sub];
				}

				// Safety sweep: if grace already expired on a scheduler tick (not explicit customer card update), exhaust immediately.
				if (
					Subscription::STATE_PAST_DUE === $sub->getState() &&
					SubscriptionDunningAttempt::SOURCE_SCHEDULER === $source &&
					null !== $sub->getGracePeriodEndsAt() &&
					$sub->getGracePeriodEndsAt() < $now
				) {
					$outcome = $this->exhaustLocked($sub, $schedule, $now);

					return ['mode' => 'exhausted', 'outcome' => $outcome, 'sub' => $sub, 'plan' => $plan, 'schedule' => $schedule];
				}

				$gateway = $this->gatewayRegistry->getRecurring($sub->getGatewayCode());
				if (null === $gateway) {
					if (null !== $sub->getNextRetryAt()) {
						$sub->setNextRetryAt(null);
						$this->entityManager->flush();
					}

					return ['mode' => 'skip', 'sub' => $sub, 'reason' => 'No recurring gateway registered.'];
				}

				if (RecurringBillingGatewayInterface::AUTHORITY_GATEWAY_MANAGED === $gateway->getBillingAuthority()) {
					if (null !== $sub->getNextRetryAt()) {
						$sub->setNextRetryAt(null);
						$this->entityManager->flush();
					}

					return ['mode' => 'skip', 'sub' => $sub, 'reason' => 'Gateway manages recurring retries natively.'];
				}

				$tokenRef = trim($sub->getPaymentMethodTokenRef() ?? '');
				if ('' === $tokenRef) {
					return ['mode' => 'no_token', 'sub' => $sub, 'plan' => $plan, 'schedule' => $schedule];
				}

				if (null === $plan) {
					if (null !== $sub->getNextRetryAt()) {
						$sub->setNextRetryAt(null);
						$this->entityManager->flush();
					}

					return ['mode' => 'skip', 'sub' => $sub, 'reason' => 'Subscription plan not found.'];
				}

				$cycleId = $sub->getActiveCycleId();
				$nextAttemptNumber = $sub->getDunningAttemptCount() + 1;
				$idempotencyKey = $overrideIdempotencyKey ?? sprintf(
					'sub:%d:cycle:%d:attempt:%d',
					$subscriptionId,
					$cycleId ?? 0,
					$nextAttemptNumber,
				);

				$staleCutoff = $now->modify(sprintf('-%d minutes', self::STALE_PENDING_MINUTES));
				$attemptRepo = $this->entityManager->getRepository(SubscriptionDunningAttempt::class);
				$existing = $attemptRepo->findOneBy(['siteId' => $siteId, 'idempotencyKey' => $idempotencyKey]);
				if ($existing instanceof SubscriptionDunningAttempt) {
					if (SubscriptionDunningAttempt::STATUS_SUCCEEDED === $existing->getStatus()) {
						return ['mode' => 'in_flight', 'sub' => $sub, 'attempt' => $existing];
					}
					if (SubscriptionDunningAttempt::STATUS_PENDING === $existing->getStatus()) {
						if ($existing->getAttemptedAt() >= $staleCutoff) {
							return ['mode' => 'in_flight', 'sub' => $sub, 'attempt' => $existing];
						}

						// Reclaim stale pending attempt reusing the same idempotency key to prevent double-charge.
						$existing->reclaimStalePending($now, $source);
						$sub->setLastPaymentAttemptAt($now);
						$this->entityManager->flush();

						return [
							'mode' => 'charge',
							'attemptId' => (int) $existing->getId(),
							'idempotencyKey' => $existing->getIdempotencyKey(),
							'gateway' => $gateway,
							'tokenRef' => $tokenRef,
							'externalCustomerId' => $sub->getExternalCustomerId(),
							'amount' => new Money($plan->getPriceMinor(), $plan->getCurrencyCode()),
						];
					}
				}

				if (null !== $cycleId) {
					$pendingForCycle = $attemptRepo->findOneBy([
						'siteId' => $siteId,
						'cycleId' => $cycleId,
						'status' => SubscriptionDunningAttempt::STATUS_PENDING,
					]);
					if ($pendingForCycle instanceof SubscriptionDunningAttempt) {
						if ($pendingForCycle->getAttemptedAt() >= $staleCutoff) {
							return ['mode' => 'in_flight', 'sub' => $sub, 'attempt' => $pendingForCycle];
						}

						$pendingForCycle->reclaimStalePending($now, $source);
						$sub->setLastPaymentAttemptAt($now);
						$this->entityManager->flush();

						return [
							'mode' => 'charge',
							'attemptId' => (int) $pendingForCycle->getId(),
							'idempotencyKey' => $pendingForCycle->getIdempotencyKey(),
							'gateway' => $gateway,
							'tokenRef' => $tokenRef,
							'externalCustomerId' => $sub->getExternalCustomerId(),
							'amount' => new Money($plan->getPriceMinor(), $plan->getCurrencyCode()),
						];
					}
				}

				$attempt = new SubscriptionDunningAttempt(
					siteId: $siteId,
					subscriptionId: $subscriptionId,
					cycleId: $cycleId,
					attemptNumber: $nextAttemptNumber,
					source: $source,
					idempotencyKey: $idempotencyKey,
					gatewayCode: $sub->getGatewayCode(),
					attemptedAt: $now,
				);
				$this->entityManager->persist($attempt);
				$sub->setLastPaymentAttemptAt($now);
				$this->entityManager->flush();

				return [
					'mode' => 'charge',
					'attemptId' => (int) $attempt->getId(),
					'idempotencyKey' => $idempotencyKey,
					'gateway' => $gateway,
					'tokenRef' => $tokenRef,
					'externalCustomerId' => $sub->getExternalCustomerId(),
					'amount' => new Money($plan->getPriceMinor(), $plan->getCurrencyCode()),
				];
			});

			if ('missing' === $prep['mode']) {
				return new DunningOutcome('missing', Subscription::STATE_EXPIRED, Subscription::DUNNING_NONE, 0, message: 'Subscription not found.');
			}
			if ('exhausted' === $prep['mode']) {
				/** @var DunningOutcome $outcome */
				$outcome = $prep['outcome'];
				/** @var Subscription $sub */
				$sub = $prep['sub'];
				$this->afterExhaustionSideEffects($sub, $prep['plan'], $prep['schedule'], $outcome);

				return $outcome;
			}
			if ('not_due' === $prep['mode'] || 'skip' === $prep['mode']) {
				/** @var Subscription $sub */
				$sub = $prep['sub'];

				return new DunningOutcome('skipped', $sub->getState(), $sub->getDunningStatus(), $sub->getDunningAttemptCount(), message: is_string($prep['reason'] ?? null) ? $prep['reason'] : null);
			}
			if ('in_flight' === $prep['mode']) {
				/** @var Subscription $sub */
				$sub = $prep['sub'];
				/** @var SubscriptionDunningAttempt $attempt */
				$attempt = $prep['attempt'];

				return new DunningOutcome('already_in_flight', $sub->getState(), $sub->getDunningStatus(), $sub->getDunningAttemptCount(), attemptId: $attempt->getId(), message: 'A payment attempt is already in flight or completed.');
			}
			if ('no_token' === $prep['mode']) {
				/** @var Subscription $sub */
				$sub = $prep['sub'];

				return $this->recordFailureOutcome(
					$siteId,
					$subscriptionId,
					null,
					$source,
					sprintf('sub:%d:cycle:%d:attempt:%d:notok', $subscriptionId, $sub->getActiveCycleId() ?? 0, $sub->getDunningAttemptCount() + 1),
					DeclineClassifier::HARD,
					'missing_payment_method',
					'No saved payment method is attached to this subscription.',
					null,
					$now,
				);
			}

			// Phase 2: external HTTP gateway charge strictly outside any DB transaction/lock.
			/** @var RecurringBillingGatewayInterface $gateway */
			$gateway = $prep['gateway'];
			/** @var Money $amount */
			$amount = $prep['amount'];
			$attemptId = $prep['attemptId'];
			try {
				$chargeResult = $gateway->chargeOffSession(
					$siteId,
					$prep['tokenRef'],
					$amount,
					$prep['idempotencyKey'],
					$prep['externalCustomerId'],
				);
			} catch (\Throwable) {
				return $this->finalizeFailure(
					$siteId,
					$subscriptionId,
					$attemptId,
					DeclineClassifier::SOFT,
					'gateway_error',
					'Payment gateway communication error.',
					null,
					$now,
				);
			}

			$status = $chargeResult['status'];
			$gatewayRef = $chargeResult['reference'];
			$message = $chargeResult['message'];
			$declineCode = $chargeResult['declineCode'] ?? null;
			$explicitType = $chargeResult['declineType'] ?? null;

			if (in_array($status, ['captured', 'succeeded', 'paid'], true)) {
				return $this->finalizeSuccess($siteId, $subscriptionId, $attemptId, $gatewayRef, $now);
			}

			$declineType = $this->declineClassifier->classify($declineCode, $explicitType);

			return $this->finalizeFailure($siteId, $subscriptionId, $attemptId, $declineType, $declineCode, $message, $gatewayRef, $now);
		};

		if (null !== $this->profilerTimer) {
			/** @var DunningOutcome $result */
			$result = $this->profilerTimer->measure('iikiti.subscriptions.dunning.attempt_retry', $run, 'ecommerce');

			return $result;
		}

		return $run();
	}

	/**
	 * Entry point when a renewal charge or payment webhook reports failure.
	 */
	public function initiateOrRecordFailure(
		int $siteId,
		int $subscriptionId,
		?int $cycleId,
		string $source,
		string $idempotencyKey,
		?string $declineType,
		?string $declineCode,
		?string $message,
		?string $gatewayRef = null,
		?\DateTimeImmutable $now = null,
	): DunningOutcome {
		$current = $now ?? new \DateTimeImmutable();
		$classified = $this->declineClassifier->classify($declineCode, $declineType);

		return $this->recordFailureOutcome(
			$siteId,
			$subscriptionId,
			$cycleId,
			$source,
			$idempotencyKey,
			$classified,
			$declineCode,
			$message,
			$gatewayRef,
			$current,
		);
	}

	/**
	 * Recovers a past_due or exhausted-paused subscription after confirmed payment settlement.
	 */
	public function recoverSubscription(
		int $siteId,
		int $subscriptionId,
		?string $gatewayRef = null,
		?\DateTimeImmutable $now = null,
	): DunningOutcome {
		$current = $now ?? new \DateTimeImmutable();

		/** @var array{outcome: DunningOutcome, sub: ?Subscription, plan: ?SubscriptionPlan, transitioned: bool} $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $gatewayRef, $current): array {
			$this->acquireSubscriptionLock($siteId, $subscriptionId);
			$sub = $this->loadSubscription($siteId, $subscriptionId);
			if (null === $sub) {
				return ['outcome' => new DunningOutcome('missing', Subscription::STATE_EXPIRED, Subscription::DUNNING_NONE, 0), 'sub' => null, 'plan' => null, 'transitioned' => false];
			}

			$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
			$plan = $plan instanceof SubscriptionPlan ? $plan : null;

			$transitioned = $this->applyRecoveryLocked($sub, $plan, $current);

			return [
				'outcome' => new DunningOutcome(
					$transitioned ? 'recovered' : 'already_active',
					$sub->getState(),
					$sub->getDunningStatus(),
					$sub->getDunningAttemptCount(),
					message: $gatewayRef,
				),
				'sub' => $sub,
				'plan' => $plan,
				'transitioned' => $transitioned,
			];
		});

		if ($tx['transitioned'] && $tx['sub'] instanceof Subscription) {
			$this->afterRecoverySideEffects($tx['sub'], $tx['plan'], $gatewayRef);
		}

		return $tx['outcome'];
	}

	public function extendGracePeriod(
		int $siteId,
		int $subscriptionId,
		\DateTimeImmutable $newGraceEndsAt,
		?string $reason = null,
		?\DateTimeImmutable $now = null,
	): Subscription {
		$current = $now ?? new \DateTimeImmutable();
		$maxEnd = $current->modify(sprintf('+%d days', self::MAX_GRACE_EXTENSION_DAYS));
		if ($newGraceEndsAt <= $current) {
			throw new \InvalidArgumentException('New grace period end must be in the future.');
		}
		if ($newGraceEndsAt > $maxEnd) {
			throw new \InvalidArgumentException(sprintf('Grace period cannot be extended beyond %d days from now.', self::MAX_GRACE_EXTENSION_DAYS));
		}

		$sub = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $newGraceEndsAt, $current): Subscription {
			$this->acquireSubscriptionLock($siteId, $subscriptionId);
			$sub = $this->loadSubscription($siteId, $subscriptionId);
			if (null === $sub) {
				throw new \OutOfBoundsException('Subscription not found.');
			}
			if (Subscription::STATE_PAST_DUE !== $sub->getState()) {
				throw new \DomainException('Grace period can only be extended for past_due subscriptions.');
			}

			$sub->setGracePeriodEndsAt($newGraceEndsAt);
			$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
			$plan = $plan instanceof SubscriptionPlan ? $plan : null;
			$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);
			$canReArmRetry = DeclineClassifier::HARD !== $sub->getLastFailureType() ||
				DunningSchedule::HARD_DECLINE_NORMAL === $schedule->hardDeclinePolicy;
			if (null === $sub->getNextRetryAt() && Subscription::DUNNING_IN_PROGRESS === $sub->getDunningStatus() && $canReArmRetry) {
				$sub->setNextRetryAt($current->modify('+24 hours') <= $newGraceEndsAt ? $current->modify('+24 hours') : $newGraceEndsAt);
			}
			$this->entityManager->flush();

			return $sub;
		});

		$this->entitlementService->syncUserGroupMemberships($siteId, $sub->getUserId());
		$this->auditRecorder->record(
			sprintf('Extended subscription #%d grace period to %s', $subscriptionId, $newGraceEndsAt->format(\DateTimeInterface::ATOM)),
			'ecom_dunning_grace_extended',
			'ecommerce_subscription',
			$subscriptionId,
			[
				'grace_period_ends_at' => $newGraceEndsAt->format(\DateTimeInterface::ATOM),
				'reason' => null !== $reason ? mb_substr(trim($reason), 0, 200) : null,
			],
			siteId: $siteId,
		);

		return $sub;
	}

	public function forceExhaust(int $siteId, int $subscriptionId, ?\DateTimeImmutable $now = null): DunningOutcome
	{
		$current = $now ?? new \DateTimeImmutable();

		/** @var array{outcome: DunningOutcome, sub: ?Subscription, plan: ?SubscriptionPlan, schedule: ?DunningScheduleData} $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $current): array {
			$this->acquireSubscriptionLock($siteId, $subscriptionId);
			$sub = $this->loadSubscription($siteId, $subscriptionId);
			if (null === $sub) {
				throw new \OutOfBoundsException('Subscription not found.');
			}
			if (Subscription::STATE_PAST_DUE !== $sub->getState()) {
				throw new \DomainException('Only past_due subscriptions can be exhausted.');
			}

			$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
			$plan = $plan instanceof SubscriptionPlan ? $plan : null;
			$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);
			$outcome = $this->exhaustLocked($sub, $schedule, $current);

			return ['outcome' => $outcome, 'sub' => $sub, 'plan' => $plan, 'schedule' => $schedule];
		});

		if ($tx['sub'] instanceof Subscription) {
			$this->afterExhaustionSideEffects($tx['sub'], $tx['plan'], $tx['schedule'], $tx['outcome']);
		}

		return $tx['outcome'];
	}

	private function recordFailureOutcome(
		int $siteId,
		int $subscriptionId,
		?int $cycleId,
		string $source,
		string $idempotencyKey,
		string $declineType,
		?string $declineCode,
		?string $message,
		?string $gatewayRef,
		\DateTimeImmutable $now,
	): DunningOutcome {
		/** @var array<string, mixed> $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $cycleId, $source, $idempotencyKey, $declineType, $declineCode, $message, $gatewayRef, $now): array {
			$this->acquireSubscriptionLock($siteId, $subscriptionId);
			$sub = $this->loadSubscription($siteId, $subscriptionId);
			if (null === $sub) {
				return ['mode' => 'missing'];
			}

			$existing = $this->entityManager->getRepository(SubscriptionDunningAttempt::class)->findOneBy([
				'siteId' => $siteId,
				'idempotencyKey' => $idempotencyKey,
			]);
			if ($existing instanceof SubscriptionDunningAttempt) {
				return ['mode' => 'duplicate', 'sub' => $sub, 'attempt' => $existing];
			}

			if (null !== $cycleId && null === $sub->getActiveCycleId()) {
				$sub->setActiveCycleId($cycleId);
			}

			$attemptNumber = $sub->getDunningAttemptCount() + 1;
			$attempt = new SubscriptionDunningAttempt(
				siteId: $siteId,
				subscriptionId: $subscriptionId,
				cycleId: $sub->getActiveCycleId(),
				attemptNumber: $attemptNumber,
				source: $source,
				idempotencyKey: $idempotencyKey,
				gatewayCode: $sub->getGatewayCode(),
				attemptedAt: $now,
			);
			$attempt->markFailed($declineType, $declineCode, $message, $gatewayRef);
			$this->entityManager->persist($attempt);
			$this->entityManager->flush();

			return $this->applyFailureTransitionLocked($sub, $attempt, $declineType, $declineCode, $message, $now);
		});

		return $this->dispatchPostFailureSideEffects($tx, $now);
	}

	private function finalizeSuccess(
		int $siteId,
		int $subscriptionId,
		int $attemptId,
		?string $gatewayRef,
		\DateTimeImmutable $now,
	): DunningOutcome {
		/** @var array{outcome: DunningOutcome, sub: ?Subscription, plan: ?SubscriptionPlan, transitioned: bool} $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $attemptId, $gatewayRef, $now): array {
			$this->acquireSubscriptionLock($siteId, $subscriptionId);
			$attempt = $this->entityManager->find(SubscriptionDunningAttempt::class, $attemptId);
			if ($attempt instanceof SubscriptionDunningAttempt) {
				$this->entityManager->refresh($attempt);
				$attempt->markSucceeded($gatewayRef);
			}

			$sub = $this->loadSubscription($siteId, $subscriptionId);
			if (null === $sub) {
				$this->entityManager->flush();

				return ['outcome' => new DunningOutcome('missing', Subscription::STATE_EXPIRED, Subscription::DUNNING_NONE, 0), 'sub' => null, 'plan' => null, 'transitioned' => false];
			}

			$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
			$plan = $plan instanceof SubscriptionPlan ? $plan : null;
			$transitioned = $this->applyRecoveryLocked($sub, $plan, $now);

			return [
				'outcome' => new DunningOutcome(
					'recovered',
					$sub->getState(),
					$sub->getDunningStatus(),
					$sub->getDunningAttemptCount(),
					attemptId: $attemptId,
					message: $gatewayRef,
				),
				'sub' => $sub,
				'plan' => $plan,
				'transitioned' => $transitioned,
			];
		});

		if ($tx['transitioned'] && $tx['sub'] instanceof Subscription) {
			$this->afterRecoverySideEffects($tx['sub'], $tx['plan'], $gatewayRef);
		}

		return $tx['outcome'];
	}

	private function finalizeFailure(
		int $siteId,
		int $subscriptionId,
		int $attemptId,
		string $declineType,
		?string $declineCode,
		?string $message,
		?string $gatewayRef,
		\DateTimeImmutable $now,
	): DunningOutcome {
		/** @var array<string, mixed> $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $attemptId, $declineType, $declineCode, $message, $gatewayRef, $now): array {
			$this->acquireSubscriptionLock($siteId, $subscriptionId);
			$attempt = $this->entityManager->find(SubscriptionDunningAttempt::class, $attemptId);
			if ($attempt instanceof SubscriptionDunningAttempt) {
				$this->entityManager->refresh($attempt);
			}
			$sub = $this->loadSubscription($siteId, $subscriptionId);
			if (!$attempt instanceof SubscriptionDunningAttempt || null === $sub) {
				return ['mode' => 'missing'];
			}

			$attempt->markFailed($declineType, $declineCode, $message, $gatewayRef);

			return $this->applyFailureTransitionLocked($sub, $attempt, $declineType, $declineCode, $message, $now);
		});

		return $this->dispatchPostFailureSideEffects($tx, $now);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function applyFailureTransitionLocked(
		Subscription $sub,
		SubscriptionDunningAttempt $attempt,
		string $declineType,
		?string $declineCode,
		?string $message,
		\DateTimeImmutable $now,
	): array {
		$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
		$plan = $plan instanceof SubscriptionPlan ? $plan : null;
		$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);

		if (in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], true) && $this->workflow->can($sub, 'renew_fail')) {
			$this->workflow->apply($sub, 'renew_fail');
			$sub->setDunningScheduleId($schedule->scheduleId);
			$sub->setDunningStartedAt($now);
			$sub->setGracePeriodEndsAt($now->modify(sprintf('+%d hours', $schedule->gracePeriodHours)));
			$sub->setDunningStatus(Subscription::DUNNING_IN_PROGRESS);
		}

		$sub->incrementDunningAttemptCount();
		$sub->setLastPaymentAttemptAt($now);
		$sub->recordFailureDetails($declineType, $declineCode, $message);

		$attemptCount = $sub->getDunningAttemptCount();

		// Re-decline on an already exhausted-paused subscription: keep exhausted and do not schedule retries or send initial failure mail.
		if (Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus()) {
			$sub->setNextRetryAt(null);
			$this->entityManager->flush();

			return [
				'mode' => 'failed_exhausted',
				'sub' => $sub,
				'attempt' => $attempt,
				'outcome' => new DunningOutcome(
					'failed_exhausted',
					$sub->getState(),
					$sub->getDunningStatus(),
					$attemptCount,
					attemptId: $attempt->getId(),
					message: self::safeCustomerFailureReason($declineType),
				),
			];
		}

		$graceEndsAt = $sub->getGracePeriodEndsAt() ?? $now->modify(sprintf('+%d hours', $schedule->gracePeriodHours));
		$dunningStartedAt = $sub->getDunningStartedAt() ?? $now;
		$isHard = DeclineClassifier::HARD === $declineType;

		// Hard decline: immediate exhaustion policy.
		if ($isHard && DunningSchedule::HARD_DECLINE_IMMEDIATE_EXHAUST === $schedule->hardDeclinePolicy && Subscription::STATE_PAST_DUE === $sub->getState()) {
			$outcome = $this->exhaustLocked($sub, $schedule, $now, $attempt->getId());

			return ['mode' => 'exhausted', 'outcome' => $outcome, 'sub' => $sub, 'plan' => $plan, 'schedule' => $schedule, 'attempt' => $attempt];
		}

		$gateway = $this->gatewayRegistry->getRecurring($sub->getGatewayCode());
		$isGatewayManaged = null !== $gateway && RecurringBillingGatewayInterface::AUTHORITY_GATEWAY_MANAGED === $gateway->getBillingAuthority();

		$currentStep = $schedule->getStep($attemptCount);
		$nextStepNumber = $attemptCount + 1;
		$retriesExhausted = $attemptCount >= $schedule->getMaxAttempts();
		$graceExpired = $graceEndsAt < $now;

		if (Subscription::STATE_PAST_DUE === $sub->getState() && ($graceExpired || ($retriesExhausted && !$isHard) || ($retriesExhausted && DunningSchedule::HARD_DECLINE_NORMAL === $schedule->hardDeclinePolicy))) {
			$outcome = $this->exhaustLocked($sub, $schedule, $now, $attempt->getId());

			return ['mode' => 'exhausted', 'outcome' => $outcome, 'sub' => $sub, 'plan' => $plan, 'schedule' => $schedule, 'attempt' => $attempt];
		}

		// Hard decline keeping grace: stop automated retries, keep grace window open for customer card update.
		if ($isHard && DunningSchedule::HARD_DECLINE_SKIP_KEEP_GRACE === $schedule->hardDeclinePolicy) {
			$sub->setNextRetryAt(null);
		} elseif ($isGatewayManaged) {
			$sub->setNextRetryAt(null);
		} else {
			$nextRetryAt = $this->retryScheduler->computeNextRetryAt(
				$schedule,
				$dunningStartedAt,
				$graceEndsAt,
				(int) $sub->getId(),
				$nextStepNumber,
				$now,
				$declineType,
			);
			$sub->setNextRetryAt($nextRetryAt);
		}

		$emailSenderKey = null !== $currentStep ? $currentStep['emailSenderKey'] : EcommerceSubscriptionsEmailSenderProvider::RENEWAL_FAILED;
		$subjectOverride = null !== $currentStep ? $currentStep['subjectOverride'] : null;
		$sendLink = null !== $currentStep ? $currentStep['sendCardUpdateLink'] : true;

		$this->entityManager->flush();

		return [
			'mode' => 'retry_scheduled',
			'sub' => $sub,
			'plan' => $plan,
			'schedule' => $schedule,
			'attempt' => $attempt,
			'emailSenderKey' => $emailSenderKey,
			'subjectOverride' => $subjectOverride,
			'sendCardUpdateLink' => $sendLink,
			'outcome' => new DunningOutcome(
				'failed_retry_scheduled',
				$sub->getState(),
				$sub->getDunningStatus(),
				$attemptCount,
				attemptId: $attempt->getId(),
				nextRetryAt: $sub->getNextRetryAt(),
				gracePeriodEndsAt: $sub->getGracePeriodEndsAt(),
				emailSenderKey: $emailSenderKey,
				message: self::safeCustomerFailureReason($declineType),
			),
		];
	}

	private function applyRecoveryLocked(Subscription $sub, ?SubscriptionPlan $plan, \DateTimeImmutable $now): bool
	{
		$wasDunning = in_array($sub->getState(), [Subscription::STATE_PAST_DUE, Subscription::STATE_PAUSED], true) &&
			in_array($sub->getDunningStatus(), [Subscription::DUNNING_IN_PROGRESS, Subscription::DUNNING_EXHAUSTED], true);

		if (!$wasDunning) {
			return false;
		}
		if ($this->workflow->can($sub, 'recover_payment')) {
			$this->workflow->apply($sub, 'recover_payment');
		}

		if (null !== $plan) {
			$period = $this->periodCalculator->advancePastNow(
				$sub->getCurrentPeriodEnd(),
				$plan->getIntervalUnit(),
				$plan->getIntervalCount(),
				$now,
			);
			$sub->setCurrentPeriod($period['start'], $period['end']);
		}

		$cycleId = $sub->getActiveCycleId();
		if (null !== $cycleId) {
			$cycle = $this->entityManager->find(SubscriptionInvoiceCycle::class, $cycleId);
			if ($cycle instanceof SubscriptionInvoiceCycle) {
				$cycle->setStatus('paid');
			}
		}

		$sub->setDunningStatus(Subscription::DUNNING_RECOVERED);
		$sub->resetDunningAttemptCount();
		$sub->setDunningStartedAt(null);
		$sub->setNextRetryAt(null);
		$sub->setGracePeriodEndsAt(null);
		$sub->setActiveCycleId(null);
		$sub->clearFailureDetails();
		$this->entityManager->flush();

		return true;
	}

	private function exhaustLocked(
		Subscription $sub,
		DunningScheduleData $schedule,
		\DateTimeImmutable $now,
		?int $attemptId = null,
	): DunningOutcome {
		$transition = DunningSchedule::EXHAUSTION_PAUSE === $schedule->exhaustionAction ? 'suspend' : 'expire';
		if ($this->workflow->can($sub, $transition)) {
			$this->workflow->apply($sub, $transition);
		} elseif ($this->workflow->can($sub, 'expire')) {
			$this->workflow->apply($sub, 'expire');
		}

		$cycleId = $sub->getActiveCycleId();
		if (null !== $cycleId) {
			$cycle = $this->entityManager->find(SubscriptionInvoiceCycle::class, $cycleId);
			if ($cycle instanceof SubscriptionInvoiceCycle) {
				$cycle->setStatus('failed');
			}
		}

		$sub->setDunningStatus(Subscription::DUNNING_EXHAUSTED);
		$sub->setNextRetryAt(null);
		$sub->setGracePeriodEndsAt(null);
		$sub->setActiveCycleId(null);
		$this->entityManager->flush();

		$senderKey = Subscription::STATE_PAUSED === $sub->getState() ?
			EcommerceSubscriptionsEmailSenderProvider::SUSPENDED :
			EcommerceSubscriptionsEmailSenderProvider::EXPIRED;

		return new DunningOutcome(
			'exhausted',
			$sub->getState(),
			$sub->getDunningStatus(),
			$sub->getDunningAttemptCount(),
			attemptId: $attemptId,
			emailSenderKey: $senderKey,
			message: Subscription::STATE_PAUSED === $sub->getState() ?
				'Dunning exhausted; subscription suspended.' :
				'Dunning exhausted; subscription expired.',
		);
	}

	/**
	 * @param array<string, mixed> $tx
	 */
	private function dispatchPostFailureSideEffects(array $tx, \DateTimeImmutable $now): DunningOutcome
	{
		if ('missing' === $tx['mode']) {
			return new DunningOutcome('missing', Subscription::STATE_EXPIRED, Subscription::DUNNING_NONE, 0);
		}
		if ('duplicate' === $tx['mode']) {
			/** @var Subscription $sub */
			$sub = $tx['sub'];
			/** @var SubscriptionDunningAttempt $attempt */
			$attempt = $tx['attempt'];

			return new DunningOutcome('duplicate', $sub->getState(), $sub->getDunningStatus(), $sub->getDunningAttemptCount(), attemptId: $attempt->getId());
		}
		if ('exhausted' === $tx['mode']) {
			/** @var DunningOutcome $outcome */
			$outcome = $tx['outcome'];
			/** @var Subscription $sub */
			$sub = $tx['sub'];
			$this->afterExhaustionSideEffects($sub, $tx['plan'] ?? null, $tx['schedule'] ?? null, $outcome);

			return $outcome;
		}
		if ('failed_exhausted' === $tx['mode']) {
			/** @var DunningOutcome $outcome */
			$outcome = $tx['outcome'];
			/** @var Subscription $sub */
			$sub = $tx['sub'];
			/** @var SubscriptionDunningAttempt $attempt */
			$attempt = $tx['attempt'];
			$this->auditRecorder->record(
				sprintf('Recorded re-decline attempt #%d on exhausted subscription #%d', $attempt->getAttemptNumber(), (int) $sub->getId()),
				'ecom_dunning_attempt_recorded',
				'ecommerce_subscription',
				(int) $sub->getId(),
				[
					'attempt_number' => $attempt->getAttemptNumber(),
					'source' => $attempt->getSource(),
					'decline_type' => $attempt->getDeclineType(),
					'decline_code' => $attempt->getDeclineCode(),
					'state' => $sub->getState(),
				],
				siteId: $sub->getSiteId(),
				actorType: 'system',
			);

			return $outcome;
		}

		/** @var Subscription $sub */
		$sub = $tx['sub'];
		/** @var SubscriptionPlan|null $plan */
		$plan = $tx['plan'] ?? null;
		/** @var DunningScheduleData $schedule */
		$schedule = $tx['schedule'];
		/** @var SubscriptionDunningAttempt $attempt */
		$attempt = $tx['attempt'];
		/** @var DunningOutcome $outcome */
		$outcome = $tx['outcome'];

		$siteId = $sub->getSiteId();
		$subId = (int) $sub->getId();

		// Ensure grace-period UserGroup memberships remain intact.
		$this->entitlementService->syncUserGroupMemberships($siteId, $sub->getUserId());

		$this->auditRecorder->record(
			sprintf('Recorded dunning attempt #%d (%s) for subscription #%d', $attempt->getAttemptNumber(), $attempt->getDeclineType() ?? 'soft', $subId),
			'ecom_dunning_attempt_recorded',
			'ecommerce_subscription',
			$subId,
			[
				'attempt_number' => $attempt->getAttemptNumber(),
				'source' => $attempt->getSource(),
				'decline_type' => $attempt->getDeclineType(),
				'decline_code' => $attempt->getDeclineCode(),
				'next_retry_at' => $sub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			],
			siteId: $siteId,
			actorType: 'system',
		);

		$emailSenderKey = is_string($tx['emailSenderKey'] ?? null) ? $tx['emailSenderKey'] : null;
		if (null !== $emailSenderKey) {
			$rawToken = null;
			if (($tx['sendCardUpdateLink'] ?? true) === true) {
				$rawToken = $this->tokenService->mint($sub, $now)['rawToken'];
				$this->auditRecorder->record(
					sprintf('Issued card-update token for subscription #%d', $subId),
					'ecom_sub_card_tok_issued',
					'ecommerce_subscription',
					$subId,
					['attempt_number' => $attempt->getAttemptNumber()],
					siteId: $siteId,
					actorType: 'system',
				);
			}

			$eventType = match ($emailSenderKey) {
				EcommerceSubscriptionsEmailSenderProvider::DUNNING_REMINDER => SubscriptionLifecycleEvent::EVENT_DUNNING_REMINDER,
				EcommerceSubscriptionsEmailSenderProvider::DUNNING_FINAL_WARNING => SubscriptionLifecycleEvent::EVENT_DUNNING_FINAL_WARNING,
				default => SubscriptionLifecycleEvent::EVENT_RENEWAL_FAILED,
			};

			$dispatched = $this->dispatchEmailEvent($sub, $plan, $schedule, $eventType, $attempt->getAttemptNumber(), $tx['subjectOverride'] ?? null, $rawToken);
			if ($dispatched) {
				$attempt->recordEmailSent($emailSenderKey, $now);
				$this->entityManager->flush();
			}
		}

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'ecommerce.subscription.payment_failed',
			[
				'subscription_id' => $subId,
				'site_id' => $siteId,
				'user_id' => $sub->getUserId(),
				'plan_id' => $sub->getPlanId(),
				'attempt_number' => $attempt->getAttemptNumber(),
				'decline_type' => $attempt->getDeclineType(),
				'decline_code' => $attempt->getDeclineCode(),
				'grace_period_ends_at' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			],
		);

		return $outcome;
	}

	private function afterRecoverySideEffects(Subscription $sub, ?SubscriptionPlan $plan, ?string $gatewayRef): void
	{
		$siteId = $sub->getSiteId();
		$subId = (int) $sub->getId();
		$this->tokenService->revokeAllForSubscription($siteId, $subId);
		$this->entitlementService->syncUserGroupMemberships($siteId, $sub->getUserId());

		$this->auditRecorder->record(
			sprintf('Subscription #%d recovered after payment settlement', $subId),
			'ecom_dunning_recovered',
			'ecommerce_subscription',
			$subId,
			['has_reference' => null !== $gatewayRef && '' !== $gatewayRef],
			siteId: $siteId,
			actorType: 'system',
		);

		$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);
		$this->dispatchEmailEvent($sub, $plan, $schedule, SubscriptionLifecycleEvent::EVENT_RECOVERED, 0, null, null);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'ecommerce.subscription.recovered',
			[
				'subscription_id' => $subId,
				'site_id' => $siteId,
				'user_id' => $sub->getUserId(),
				'plan_id' => $sub->getPlanId(),
			],
		);
	}

	private function afterExhaustionSideEffects(
		Subscription $sub,
		?SubscriptionPlan $plan,
		?DunningScheduleData $schedule,
		DunningOutcome $outcome,
	): void {
		$siteId = $sub->getSiteId();
		$subId = (int) $sub->getId();
		$this->tokenService->revokeAllForSubscription($siteId, $subId);
		$this->entitlementService->syncUserGroupMemberships($siteId, $sub->getUserId());

		$this->auditRecorder->record(
			sprintf('Subscription #%d dunning exhausted; transitioned to %s', $subId, $sub->getState()),
			'ecom_dunning_exhausted',
			'ecommerce_subscription',
			$subId,
			['state' => $sub->getState(), 'attempts' => $sub->getDunningAttemptCount()],
			siteId: $siteId,
			actorType: 'system',
		);

		$eventType = Subscription::STATE_PAUSED === $sub->getState() ?
			SubscriptionLifecycleEvent::EVENT_SUSPENDED :
			SubscriptionLifecycleEvent::EVENT_EXPIRED;
		$resolvedSchedule = $schedule ?? $this->scheduleResolver->resolveForSubscription($sub, $plan);
		$this->dispatchEmailEvent($sub, $plan, $resolvedSchedule, $eventType, $sub->getDunningAttemptCount(), null, null);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'ecommerce.subscription.dunning_exhausted',
			[
				'subscription_id' => $subId,
				'site_id' => $siteId,
				'user_id' => $sub->getUserId(),
				'plan_id' => $sub->getPlanId(),
				'state' => $sub->getState(),
				'attempts' => $sub->getDunningAttemptCount(),
			],
		);

		unset($outcome);
	}

	private function dispatchEmailEvent(
		Subscription $sub,
		?SubscriptionPlan $plan,
		DunningScheduleData $schedule,
		string $eventType,
		int $attemptNumber,
		?string $subjectOverride,
		#[\SensitiveParameter]
		?string $rawToken,
	): bool {
		$user = $this->entityManager->find(User::class, $sub->getUserId());
		$email = $user instanceof User ? ($user->getEmails()[0] ?? '') : '';
		if ('' === trim($email) || null === $sub->getId()) {
			return false;
		}

		$amountMinor = $plan?->getPriceMinor() ?? 0;
		$currency = $plan?->getCurrencyCode() ?? 'USD';

		$context = [
			'cycleId' => $sub->getActiveCycleId() ?? 0,
			'planName' => null !== $plan ? sprintf('Plan #%d', (int) $plan->getId()) : 'Subscription',
			'amountFormatted' => sprintf('%s %.2f', $currency, $amountMinor / 100),
			'currencyCode' => $currency,
			'attemptNumber' => $attemptNumber,
			'maxAttempts' => $schedule->getMaxAttempts(),
			'nextRetryDate' => $sub->getNextRetryAt()?->format('Y-m-d H:i \U\T\C') ?? '',
			'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format('Y-m-d H:i \U\T\C') ?? '',
			'failureReason' => self::safeCustomerFailureReason($sub->getLastFailureType()),
			'cardUpdateToken' => $rawToken,
			'subjectOverride' => $subjectOverride,
		];

		$this->eventDispatcher->dispatch(new SubscriptionLifecycleEvent(
			$sub->getSiteId(),
			$sub->getId(),
			$eventType,
			$email,
			$context,
		));

		return true;
	}

	private static function safeCustomerFailureReason(?string $declineType): string
	{
		return DeclineClassifier::HARD === $declineType ?
			'Your payment method was declined by your card issuer. Please update your payment method.' :
			'We were unable to process your payment. Please check your payment method or try again.';
	}

	private function acquireSubscriptionLock(int $siteId, int $subscriptionId): void
	{
		$conn = $this->entityManager->getConnection();
		if (!$conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
			return;
		}
		$conn->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => sprintf('ecom_sub:%d:%d', $siteId, $subscriptionId)],
		);
	}

	private function loadSubscription(int $siteId, int $subscriptionId): ?Subscription
	{
		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'id' => $subscriptionId,
			'siteId' => $siteId,
		]);
		if ($sub instanceof Subscription) {
			$this->entityManager->refresh($sub);

			return $sub;
		}

		return null;
	}
}
