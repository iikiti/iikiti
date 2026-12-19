<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\MessageHandler;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionInvoiceCycle;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use iikiti\Extension\EcommerceSubscriptions\Message\ProcessSubscriptionRenewalMessage;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionEntitlementService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionPeriodCalculator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Processes due active/trialing subscription renewals on the ecommerce_billing transport.
 * Owns idempotent SubscriptionInvoiceCycle creation and hands off failed charges to dunning.
 */
#[AsMessageHandler]
final readonly class ProcessSubscriptionRenewalHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		#[Autowire(service: 'state_machine.ecommerce_subscription')]
		private WorkflowInterface $workflow,
		private PaymentGatewayRegistry $gatewayRegistry,
		private SubscriptionPeriodCalculator $periodCalculator,
		private SubscriptionDunningService $dunningService,
		private SubscriptionEntitlementService $entitlementService,
		private AuditRecorder $auditRecorder,
		private EventDispatcherInterface $eventDispatcher,
		private ?PublishedContentContext $publishedContext = null,
	) {
	}

	public function __invoke(ProcessSubscriptionRenewalMessage $message): void
	{
		$site = $this->entityManager->find(Site::class, $message->siteId);
		if (!$site instanceof Site) {
			return;
		}

		SiteRegistry::pushSite($site);
		try {
			$run = fn () => $this->process($message->siteId, $message->subscriptionId);
			if (null !== $this->publishedContext) {
				$this->publishedContext->runLiveOnly($run);
			} else {
				$run();
			}
		} finally {
			SiteRegistry::popSite();
		}
	}

	private function process(int $siteId, int $subscriptionId): void
	{
		$now = new \DateTimeImmutable();

		$prep = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $now): array {
			$conn = $this->entityManager->getConnection();
			if ($conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
				$conn->executeStatement(
					'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
					['lockKey' => sprintf('ecom_sub:%d:%d', $siteId, $subscriptionId)],
				);
			}

			$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
				'id' => $subscriptionId,
				'siteId' => $siteId,
			]);
			if (!$sub instanceof Subscription) {
				return ['mode' => 'skip'];
			}
			$this->entityManager->refresh($sub);

			if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], true)) {
				return ['mode' => 'skip'];
			}

			if ($sub->getCurrentPeriodEnd() > $now) {
				return ['mode' => 'skip'];
			}

			if ($sub->isCancelAtPeriodEnd()) {
				if ($this->workflow->can($sub, 'cancel')) {
					$this->workflow->apply($sub, 'cancel');
					$sub->setCancelAtPeriodEnd(false);
					$this->entityManager->flush();

					return ['mode' => 'cancelled', 'userId' => $sub->getUserId()];
				}

				return ['mode' => 'skip'];
			}

			$gateway = $this->gatewayRegistry->getRecurring($sub->getGatewayCode());
			if (null === $gateway || RecurringBillingGatewayInterface::AUTHORITY_GATEWAY_MANAGED === $gateway->getBillingAuthority()) {
				return ['mode' => 'skip'];
			}

			$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
			if (!$plan instanceof SubscriptionPlan) {
				return ['mode' => 'skip'];
			}

			$periodStart = $sub->getCurrentPeriodEnd();
			$periodEnd = $this->periodCalculator->addInterval($periodStart, $plan->getIntervalUnit(), $plan->getIntervalCount());
			$idempotencyKey = sprintf('sub:%d:cycle:%s:%s', $subscriptionId, $periodStart->format('YmdHis'), $periodEnd->format('YmdHis'));

			$cycleRepo = $this->entityManager->getRepository(SubscriptionInvoiceCycle::class);
			$cycle = $cycleRepo->findOneBy(['siteId' => $siteId, 'idempotencyKey' => $idempotencyKey]);
			if (!$cycle instanceof SubscriptionInvoiceCycle) {
				$cycle = new SubscriptionInvoiceCycle($siteId, $subscriptionId, $periodStart, $periodEnd, $idempotencyKey);
				$this->entityManager->persist($cycle);
				$this->entityManager->flush();
			}

			if ('paid' === $cycle->getStatus()) {
				return ['mode' => 'skip'];
			}

			$cycleId = $cycle->getId();
			$sub->setActiveCycleId($cycleId);
			$this->entityManager->flush();

			$tokenRef = trim($sub->getPaymentMethodTokenRef() ?? '');
			$pmSuffix = '' !== $tokenRef ? ':pm:'.substr(hash('sha256', $tokenRef), 0, 8) : '';

			return [
				'mode' => 'charge',
				'gateway' => $gateway,
				'cycleId' => (int) $cycleId,
				'idempotencyKey' => $idempotencyKey.':renewal'.$pmSuffix,
				'tokenRef' => $tokenRef,
				'externalCustomerId' => $sub->getExternalCustomerId(),
				'amount' => new Money($plan->getPriceMinor(), $plan->getCurrencyCode()),
				'periodStart' => $periodStart,
				'periodEnd' => $periodEnd,
				'wasTrialing' => Subscription::STATE_TRIALING === $sub->getState(),
			];
		});

		if ('cancelled' === $prep['mode']) {
			$userId = $prep['userId'];
			$this->entitlementService->syncUserGroupMemberships($siteId, $userId);
			$this->auditRecorder->record(
				sprintf('Subscription #%d cancelled at period end', $subscriptionId),
				'ecom_subscription_transitioned',
				'ecommerce_subscription',
				$subscriptionId,
				['transition' => 'cancel', 'reason' => 'cancel_at_period_end'],
				siteId: $siteId,
				actorType: 'system',
			);

			return;
		}

		if ('charge' !== $prep['mode']) {
			return;
		}

		$cycleId = $prep['cycleId'];
		$idempotencyKey = $prep['idempotencyKey'];
		$tokenRef = $prep['tokenRef'];
		if ('' === $tokenRef) {
			$this->dunningService->initiateOrRecordFailure(
				$siteId,
				$subscriptionId,
				$cycleId,
				'renewal',
				$idempotencyKey,
				'hard',
				'missing_payment_method',
				'No saved payment method is attached to this subscription.',
				null,
				$now,
			);

			return;
		}

		/** @var RecurringBillingGatewayInterface $gateway */
		$gateway = $prep['gateway'];
		/** @var Money $amount */
		$amount = $prep['amount'];
		$result = $gateway->chargeOffSession($siteId, $tokenRef, $amount, $idempotencyKey, $prep['externalCustomerId']);
		$status = $result['status'];

		if (!in_array($status, ['captured', 'succeeded', 'paid'], true)) {
			$this->dunningService->initiateOrRecordFailure(
				$siteId,
				$subscriptionId,
				$cycleId,
				'renewal',
				$idempotencyKey,
				is_string($result['declineType'] ?? null) ? $result['declineType'] : null,
				is_string($result['declineCode'] ?? null) ? $result['declineCode'] : null,
				is_string($result['message'] ?? null) ? $result['message'] : 'Renewal payment failed.',
				is_string($result['reference'] ?? null) ? $result['reference'] : null,
				$now,
			);

			return;
		}

		/** @var \DateTimeImmutable $periodStart */
		$periodStart = $prep['periodStart'];
		/** @var \DateTimeImmutable $periodEnd */
		$periodEnd = $prep['periodEnd'];
		$userId = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $cycleId, $periodStart, $periodEnd): ?int {
			$conn = $this->entityManager->getConnection();
			if ($conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
				$conn->executeStatement(
					'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
					['lockKey' => sprintf('ecom_sub:%d:%d', $siteId, $subscriptionId)],
				);
			}

			$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
				'id' => $subscriptionId,
				'siteId' => $siteId,
			]);
			if (!$sub instanceof Subscription) {
				return null;
			}
			$this->entityManager->refresh($sub);

			$cycle = $this->entityManager->find(SubscriptionInvoiceCycle::class, $cycleId);
			if ($cycle instanceof SubscriptionInvoiceCycle) {
				$this->entityManager->refresh($cycle);
				if ('paid' === $cycle->getStatus()) {
					return null;
				}
			}

			if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], true)) {
				return null;
			}

			if (Subscription::STATE_TRIALING === $sub->getState() && $this->workflow->can($sub, 'activate')) {
				$this->workflow->apply($sub, 'activate');
			}
			$sub->setCurrentPeriod($periodStart, $periodEnd);
			$sub->setActiveCycleId(null);
			$sub->resetDunningAttemptCount();
			$sub->setDunningStatus(Subscription::DUNNING_NONE);
			$sub->clearFailureDetails();

			if ($cycle instanceof SubscriptionInvoiceCycle) {
				$cycle->setStatus('paid');
			}
			$this->entityManager->flush();

			return $sub->getUserId();
		});

		if (null !== $userId) {
			$this->entitlementService->syncUserGroupMemberships($siteId, $userId);
			$user = $this->entityManager->find(User::class, $userId);
			$email = $user instanceof User ? ($user->getEmails()[0] ?? '') : '';
			if ('' !== $email) {
				$this->eventDispatcher->dispatch(new SubscriptionLifecycleEvent(
					$siteId,
					$subscriptionId,
					SubscriptionLifecycleEvent::EVENT_RENEWED,
					$email,
					['cycleId' => $cycleId],
				));
			}
		}
	}
}
