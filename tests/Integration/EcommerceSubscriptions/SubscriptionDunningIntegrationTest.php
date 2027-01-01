<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\EcommerceSubscriptions;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommercePayments\Event\PaymentWebhookReceivedEvent;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningSchedule;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningScheduleStep;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionInvoiceCycle;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\EventSubscriber\SubscriptionWebhookSubscriber;
use iikiti\Extension\EcommerceSubscriptions\Service\DunningScheduleResolver;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateTokenService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionEntitlementService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SubscriptionDunningIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private Connection $conn;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getContainer()->get(EntityManagerInterface::class);
		$this->conn = $this->em->getConnection();
		$this->conn->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->conn->isTransactionActive()) {
			$this->conn->rollBack();
		}
		parent::tearDown();
	}

	public function testDunningLifecycleRetainsEntitlementsInGraceThenRecoversOrExhausts(): void
	{
		$container = self::getContainer();
		$suffix = bin2hex(random_bytes(4));

		$now = new \DateTimeImmutable();

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$this->em->persist($site);

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'dunning_user_'.$suffix);
		$user->setProperty('emails', ['dunning_'.$suffix.'@example.com']);
		$this->em->persist($user);

		$group = new UserGroup();
		$group->setSiteId(0);
		$group->setCreatorId(0);
		$group->setCreatedDate($now);
		$group->setProperties(new ArrayCollection());
		$group->setName('Subscribers '.$suffix);
		$this->em->persist($group);
		$this->em->flush();

		$siteId = (int) $site->getId();
		$userId = (int) $user->getId();
		$groupId = (int) $group->getId();

		$plan = new SubscriptionPlan($siteId, 1, 2900, 'USD');
		$refGroup = new \ReflectionProperty(SubscriptionPlan::class, 'grantUserGroupId');
		$refGroup->setValue($plan, $groupId);
		$this->em->persist($plan);
		$this->em->flush();

		$schedule = new DunningSchedule($siteId, 'Test Pause Schedule');
		$schedule->setIsDefault(true)->
			setGracePeriodHours(72)->
			setSmartRetryEnabled(false)->
			setExhaustionAction(DunningSchedule::EXHAUSTION_PAUSE)->
			setHardDeclinePolicy(DunningSchedule::HARD_DECLINE_NORMAL);
		$this->em->persist($schedule);
		$this->em->flush();

		$this->em->persist(new DunningScheduleStep($siteId, (int) $schedule->getId(), 1, 24, 'ecommerce.subscription_renewal_failed'));
		$this->em->persist(new DunningScheduleStep($siteId, (int) $schedule->getId(), 2, 48, 'ecommerce.subscription_dunning_final_warning'));
		$this->em->flush();

		$now = new \DateTimeImmutable();
		$sub = new Subscription($siteId, $userId, (int) $plan->getId(), 'stripe', $now->modify('-1 month'), $now->modify('-1 hour'));
		$sub->setState(Subscription::STATE_ACTIVE);
		$sub->setExternalSubscriptionId('sub_ext_'.$suffix);
		$this->em->persist($sub);
		$this->em->flush();

		$cycle = new SubscriptionInvoiceCycle($siteId, (int) $sub->getId(), $now->modify('-1 hour'), $now->modify('+1 month'), 'cyc_'.$suffix);
		$this->em->persist($cycle);
		$this->em->flush();

		/** @var SubscriptionDunningService $dunning */
		$dunning = $container->get(SubscriptionDunningService::class);
		/** @var SubscriptionEntitlementService $entitlements */
		$entitlements = $container->get(SubscriptionEntitlementService::class);
		/** @var SubscriptionCardUpdateTokenService $tokens */
		$tokens = $container->get(SubscriptionCardUpdateTokenService::class);
		/** @var DunningScheduleResolver $resolver */
		$resolver = $container->get(DunningScheduleResolver::class);
		/** @var UserGroupMembershipService $memberships */
		$memberships = $container->get(UserGroupMembershipService::class);

		$resolver->reset();

		// 1. First failure via webhook subscriber -> enters past_due with grace window intact.
		$webhookSubscriber = new SubscriptionWebhookSubscriber($this->em, $dunning);
		$webhookSubscriber->onWebhookReceived(new PaymentWebhookReceivedEvent(
			siteId: $siteId,
			gatewayCode: 'stripe',
			externalEventId: 'evt_fail_1_'.$suffix,
			eventType: 'invoice.payment_failed',
			summary: [
				'externalSubscriptionId' => 'sub_ext_'.$suffix,
				'failureCode' => 'insufficient_funds',
				'failureMessage' => 'Insufficient funds',
			],
		));

		$this->em->refresh($sub);
		self::assertSame(Subscription::STATE_PAST_DUE, $sub->getState());
		self::assertSame(Subscription::DUNNING_IN_PROGRESS, $sub->getDunningStatus());
		self::assertSame(1, $sub->getDunningAttemptCount());
		self::assertNotNull($sub->getGracePeriodEndsAt());
		self::assertNotNull($sub->getNextRetryAt());
		self::assertTrue($entitlements->hasActiveSubscription($siteId, $userId, [(int) $plan->getId()]));
		self::assertContains($groupId, $memberships->getEffectiveGroupIdsForUser($userId));

		// Duplicate webhook event is idempotent (no duplicate attempt increment).
		$dupOutcome = $dunning->initiateOrRecordFailure(
			$siteId,
			(int) $sub->getId(),
			(int) $cycle->getId(),
			SubscriptionDunningAttempt::SOURCE_WEBHOOK,
			'wh:stripe:evt_fail_1_'.$suffix,
			'soft',
			'insufficient_funds',
			'Duplicate',
		);
		self::assertSame('duplicate', $dupOutcome->action);
		$this->em->refresh($sub);
		self::assertSame(1, $sub->getDunningAttemptCount());

		// Mint card-update token and verify cross-site/cross-user isolation.
		$minted = $tokens->mint($sub);
		self::assertNotNull($tokens->verify($minted['rawToken'], $siteId, $userId, (int) $sub->getId()));
		self::assertNull($tokens->verify($minted['rawToken'], $siteId + 999, $userId, (int) $sub->getId()));
		self::assertNull($tokens->verify($minted['rawToken'], $siteId, $userId + 999, (int) $sub->getId()));

		// 2. Second failure exhausts the 2-step schedule with exhaustion_action = 'pause'.
		$second = $dunning->initiateOrRecordFailure(
			$siteId,
			(int) $sub->getId(),
			(int) $cycle->getId(),
			SubscriptionDunningAttempt::SOURCE_SCHEDULER,
			'sched_2_'.$suffix,
			'soft',
			'insufficient_funds',
			'Still insufficient',
		);
		self::assertSame('exhausted', $second->action);
		$this->em->refresh($sub);
		self::assertSame(Subscription::STATE_PAUSED, $sub->getState());
		self::assertSame(Subscription::DUNNING_EXHAUSTED, $sub->getDunningStatus());
		self::assertFalse($entitlements->hasActiveSubscription($siteId, $userId, [(int) $plan->getId()]));
		self::assertNotContains($groupId, $memberships->getEffectiveGroupIdsForUser($userId));
		self::assertNull($tokens->verify($minted['rawToken'], $siteId, $userId, (int) $sub->getId()));

		// 3. Recovery from exhausted-paused restores active state, group membership, and future period end.
		$recovered = $dunning->recoverSubscription($siteId, (int) $sub->getId(), 'pi_ok_'.$suffix);
		self::assertSame('recovered', $recovered->action);
		$this->em->refresh($sub);
		self::assertSame(Subscription::STATE_ACTIVE, $sub->getState());
		self::assertSame(Subscription::DUNNING_RECOVERED, $sub->getDunningStatus());
		self::assertSame(0, $sub->getDunningAttemptCount());
		self::assertGreaterThan($now, $sub->getCurrentPeriodEnd());
		self::assertTrue($entitlements->hasActiveSubscription($siteId, $userId, [(int) $plan->getId()]));
		self::assertContains($groupId, $memberships->getEffectiveGroupIdsForUser($userId));

		// 4. Atomic card-update service persists external_customer_id and blocks concurrent duplicate racers.
		$updateMinted = $tokens->mint($sub);
		$updateMinted['token']->setHostedSessionId('cs_race_'.$suffix);
		$this->em->flush();

		self::assertSame($updateMinted['token'], $tokens->findUsableBySiteAndHostedSession($siteId, 'cs_race_'.$suffix));

		/** @var SubscriptionCardUpdateService $cardUpdater */
		$cardUpdater = $container->get(SubscriptionCardUpdateService::class);
		$firstApply = $cardUpdater->applyVerifiedCardUpdate($siteId, (int) $sub->getId(), $updateMinted['token']->getId(), 'pm_new_'.$suffix, 'cus_new_'.$suffix, 'user');
		self::assertTrue($firstApply['applied']);

		$secondApply = $cardUpdater->applyVerifiedCardUpdate($siteId, (int) $sub->getId(), $updateMinted['token']->getId(), 'pm_stale_'.$suffix, 'cus_stale_'.$suffix, 'system');
		self::assertFalse($secondApply['applied']);

		$this->em->refresh($sub);
		self::assertSame('pm_new_'.$suffix, $sub->getPaymentMethodTokenRef());
		self::assertSame('cus_new_'.$suffix, $sub->getExternalCustomerId());
	}

	public function testRecoveryGuardsReDeclineHardDeclineGraceExtensionAndDsarScrubbing(): void
	{
		$container = self::getContainer();
		$suffix = bin2hex(random_bytes(4));
		$now = new \DateTimeImmutable();

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$this->em->persist($site);

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'dunning_reg_'.$suffix);
		$user->setProperty('emails', ['dunning_reg_'.$suffix.'@example.com']);
		$this->em->persist($user);
		$this->em->flush();

		$siteId = (int) $site->getId();
		$userId = (int) $user->getId();

		$plan = new SubscriptionPlan($siteId, 1, 1500, 'USD');
		$this->em->persist($plan);
		$this->em->flush();

		$schedule = new DunningSchedule($siteId, 'Hard Skip Schedule');
		$schedule->setIsDefault(true)->
			setGracePeriodHours(120)->
			setExhaustionAction(DunningSchedule::EXHAUSTION_PAUSE)->
			setHardDeclinePolicy(DunningSchedule::HARD_DECLINE_SKIP_KEEP_GRACE);
		$this->em->persist($schedule);
		$this->em->flush();
		$this->em->persist(new DunningScheduleStep($siteId, (int) $schedule->getId(), 1, 24, 'ecommerce.subscription_renewal_failed'));
		$this->em->persist(new DunningScheduleStep($siteId, (int) $schedule->getId(), 2, 72, 'ecommerce.subscription_dunning_final_warning'));
		$this->em->flush();

		/** @var SubscriptionDunningService $dunning */
		$dunning = $container->get(SubscriptionDunningService::class);
		/** @var DunningScheduleResolver $resolver */
		$resolver = $container->get(DunningScheduleResolver::class);
		$resolver->reset();

		// 1. Non-dunning paused/cancelled/expired subscriptions must never be mutated by recoverSubscription().
		foreach ([Subscription::STATE_PAUSED, Subscription::STATE_CANCELLED, Subscription::STATE_EXPIRED] as $nonDunningState) {
			$guardedSub = new Subscription($siteId, $userId, (int) $plan->getId(), 'stripe', $now->modify('-1 month'), $now->modify('-1 day'));
			$guardedSub->setState($nonDunningState);
			$guardedSub->setDunningStatus(Subscription::DUNNING_NONE);
			$this->em->persist($guardedSub);
			$this->em->flush();

			$res = $dunning->recoverSubscription($siteId, (int) $guardedSub->getId(), 'pi_unexpected');
			self::assertSame('already_active', $res->action);
			$this->em->refresh($guardedSub);
			self::assertSame($nonDunningState, $guardedSub->getState());
			self::assertSame(Subscription::DUNNING_NONE, $guardedSub->getDunningStatus());
			$guardedSub->setState(Subscription::STATE_EXPIRED);
		}
		$this->em->flush();

		// 2. Hard decline under skip_retries_keep_grace keeps nextRetryAt null even after extendGracePeriod().
		$hardSub = new Subscription($siteId, $userId, (int) $plan->getId(), 'stripe', $now->modify('-1 month'), $now->modify('-1 hour'));
		$hardSub->setState(Subscription::STATE_ACTIVE);
		$this->em->persist($hardSub);
		$this->em->flush();

		$dunning->initiateOrRecordFailure($siteId, (int) $hardSub->getId(), null, SubscriptionDunningAttempt::SOURCE_RENEWAL, 'hard_'.$suffix, 'hard', 'lost_card', 'Lost card');
		$this->em->refresh($hardSub);
		self::assertSame(Subscription::STATE_PAST_DUE, $hardSub->getState());
		self::assertNull($hardSub->getNextRetryAt());

		$dunning->extendGracePeriod($siteId, (int) $hardSub->getId(), $now->modify('+5 days'), 'Support extension', $now);
		$this->em->refresh($hardSub);
		self::assertNull($hardSub->getNextRetryAt());

		// 3. Re-decline on exhausted-paused returns failed_exhausted and keeps nextRetryAt null.
		$pausedSub = new Subscription($siteId, $userId, (int) $plan->getId(), 'stripe', $now->modify('-1 month'), $now->modify('-1 hour'));
		$pausedSub->setState(Subscription::STATE_PAUSED);
		$pausedSub->setDunningStatus(Subscription::DUNNING_EXHAUSTED);
		$this->em->persist($pausedSub);
		$this->em->flush();

		$reDecline = $dunning->initiateOrRecordFailure($siteId, (int) $pausedSub->getId(), null, SubscriptionDunningAttempt::SOURCE_CARD_UPDATE, 'redec_'.$suffix, 'soft', 'insufficient_funds', 'Declined again');
		self::assertSame('failed_exhausted', $reDecline->action);
		$this->em->refresh($pausedSub);
		self::assertSame(Subscription::STATE_PAUSED, $pausedSub->getState());
		self::assertSame(Subscription::DUNNING_EXHAUSTED, $pausedSub->getDunningStatus());
		self::assertNull($pausedSub->getNextRetryAt());

		// 4. Stale pending attempt older than 15 minutes is reclaimed; DSAR scrubs terminal attempts.
		$staleAttempt = new SubscriptionDunningAttempt(
			siteId: $siteId,
			subscriptionId: (int) $hardSub->getId(),
			cycleId: null,
			attemptNumber: 9,
			source: SubscriptionDunningAttempt::SOURCE_SCHEDULER,
			idempotencyKey: 'stale_'.$suffix,
			gatewayCode: 'stripe',
			attemptedAt: $now->modify('-20 minutes'),
		);
		$staleAttempt->markFailed('soft', 'processing_error', 'Sensitive bank detail', 'pi_sensitive_ref');
		$this->em->persist($staleAttempt);
		$this->em->flush();

		// Mark non-terminal subs expired so DSAR erasure proceeds.
		$hardSub->setState(Subscription::STATE_EXPIRED);
		$pausedSub->setState(Subscription::STATE_EXPIRED);
		$this->em->flush();

		/** @var \iikiti\Extension\EcommerceSubscriptions\Privacy\EcommerceSubscriptionsDataSubjectContributor $dsar */
		$dsar = $container->get(\iikiti\Extension\EcommerceSubscriptions\Privacy\EcommerceSubscriptionsDataSubjectContributor::class);
		$subject = new \iikiti\CMS\Privacy\DataSubjectIdentifier(userId: $userId, email: 'dunning_reg_'.$suffix.'@example.com', siteId: $siteId);
		$erasureCtx = new \iikiti\CMS\Privacy\DataSubjectErasureContext(siteId: $siteId);
		$erasure = $dsar->eraseSubjectData($subject, $erasureCtx);
		self::assertSame(\iikiti\CMS\Privacy\DataSubjectErasureOutcome::ANONYMIZED, $erasure->outcome);

		$this->em->refresh($staleAttempt);
		self::assertNull($staleAttempt->getFailureMessage());
		self::assertNull($staleAttempt->getGatewayReference());
		self::assertNull($staleAttempt->getDeclineCode());
	}

	public function testAtomicTokenRevocationRefreshesIdentityMapAndAttemptRetryCatchesGatewayException(): void
	{
		$container = self::getContainer();
		$suffix = bin2hex(random_bytes(4));
		$now = new \DateTimeImmutable();

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$this->em->persist($site);

		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'dunning_uow_'.$suffix);
		$user->setProperty('emails', ['dunning_uow_'.$suffix.'@example.com']);
		$this->em->persist($user);
		$this->em->flush();

		$siteId = (int) $site->getId();
		$userId = (int) $user->getId();

		$plan = new SubscriptionPlan($siteId, 1, 1900, 'USD');
		$this->em->persist($plan);
		$this->em->flush();

		$sub = new Subscription($siteId, $userId, (int) $plan->getId(), 'stripe_boom_'.$suffix, $now->modify('-1 month'), $now->modify('-1 day'));
		$sub->setState(Subscription::STATE_PAST_DUE);
		$sub->setDunningStatus(Subscription::DUNNING_IN_PROGRESS);
		$sub->setGracePeriodEndsAt($now->modify('+5 days'));
		$sub->setPaymentMethodTokenRef('pm_existing');
		$this->em->persist($sub);
		$this->em->flush();

		/** @var SubscriptionCardUpdateTokenService $tokens */
		$tokens = $container->get(SubscriptionCardUpdateTokenService::class);
		$tok1 = $tokens->mint($sub);
		$tok2 = $tokens->mint($sub);
		self::assertNull($tok2['token']->getRevokedAt());

		/** @var SubscriptionCardUpdateService $cardUpdater */
		$cardUpdater = $container->get(SubscriptionCardUpdateService::class);
		$res = $cardUpdater->applyVerifiedCardUpdate($siteId, (int) $sub->getId(), $tok1['token']->getId(), 'pm_swapped_'.$suffix, 'cus_swapped_'.$suffix, 'user');
		self::assertTrue($res['applied']);
		// Managed sibling token in Identity Map must reflect revocation immediately without manual refresh.
		self::assertNotNull($tok2['token']->getRevokedAt());

		// Attempt retry catches uncaught gateway exception and returns generic safe message.
		$boomGateway = new class('stripe_boom_'.$suffix) implements \iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface {
			public function __construct(private readonly string $code)
			{
			}

			public function getCode(): string
			{
				return $this->code;
			}

			public function getBillingAuthority(): string
			{
				return self::AUTHORITY_APP_DRIVEN;
			}

			public function supportsOffSession(): bool
			{
				return true;
			}

			public function chargeOffSession(int $siteId, string $tokenRef, \iikiti\Extension\EcommerceCore\Money\Money $amount, string $idempotencyKey, ?string $externalCustomerId = null): array
			{
				throw new \RuntimeException('SECRET_API_KEY_LEAK');
			}
		};

		$registry = new \iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry(recurringGateways: [$boomGateway]);
		$dunning = new SubscriptionDunningService(
			$this->em,
			$container->get('state_machine.ecommerce_subscription'),
			$container->get(DunningScheduleResolver::class),
			$container->get(\iikiti\Extension\EcommerceSubscriptions\Service\SmartRetryScheduler::class),
			$container->get(\iikiti\Extension\EcommerceSubscriptions\Service\DeclineClassifier::class),
			$container->get(\iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionPeriodCalculator::class),
			$container->get(SubscriptionEntitlementService::class),
			$tokens,
			$registry,
			$container->get(\iikiti\CMS\Audit\AuditRecorder::class),
			$container->get(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class),
		);
		$outcome = $dunning->attemptRetry($siteId, (int) $sub->getId(), SubscriptionDunningAttempt::SOURCE_MANUAL);
		self::assertStringNotContainsString('SECRET_API_KEY_LEAK', (string) $outcome->message);
		self::assertNotSame('already_in_flight', $outcome->action);
	}

	public function testDunningTaskOrdersNullNextRetryByGraceExpiryInsteadOfNullsLast(): void
	{
		$suffix = bin2hex(random_bytes(4));
		$now = new \DateTimeImmutable();

		$site = new Site();
		$site->setSiteId(0);
		$site->setCreatorId(0);
		$site->setCreatedDate($now);
		$this->em->persist($site);
		$this->em->flush();

		$siteId = (int) $site->getId();
		$plan = new SubscriptionPlan($siteId, 1, 1000, 'USD');
		$this->em->persist($plan);
		$this->em->flush();

		// Newer non-null soft-decline retry.
		$softSub = new Subscription($siteId, 1, (int) $plan->getId(), 'stripe', $now->modify('-1 month'), $now->modify('-1 day'));
		$softSub->setState(Subscription::STATE_PAST_DUE);
		$softSub->setDunningStatus(Subscription::DUNNING_IN_PROGRESS);
		$softSub->setNextRetryAt($now->modify('-5 minutes'));
		$softSub->setGracePeriodEndsAt($now->modify('+5 days'));
		$this->em->persist($softSub);

		// Expired grace row with a future nextRetryAt (clock skew / manual edit).
		$skewedGraceSub = new Subscription($siteId, 3, (int) $plan->getId(), 'stripe', $now->modify('-3 days'), $now->modify('-2 days'));
		$skewedGraceSub->setState(Subscription::STATE_PAST_DUE);
		$skewedGraceSub->setDunningStatus(Subscription::DUNNING_IN_PROGRESS);
		$skewedGraceSub->setNextRetryAt($now->modify('+1 hour'));
		$skewedGraceSub->setGracePeriodEndsAt($now->modify('-3 hours'));
		$this->em->persist($skewedGraceSub);

		// Older hard-decline row with NULL nextRetryAt and expired gracePeriodEndsAt.
		$hardSub = new Subscription($siteId, 2, (int) $plan->getId(), 'stripe', $now->modify('-1 month'), $now->modify('-2 days'));
		$hardSub->setState(Subscription::STATE_PAST_DUE);
		$hardSub->setDunningStatus(Subscription::DUNNING_IN_PROGRESS);
		$hardSub->setNextRetryAt(null);
		$hardSub->setGracePeriodEndsAt($now->modify('-2 hours'));
		$this->em->persist($hardSub);
		$this->em->flush();

		$dispatched = [];
		$bus = new class($dispatched) implements \Symfony\Component\Messenger\MessageBusInterface {
			/** @param list<int> $dispatched */
			public function __construct(public array &$dispatched)
			{
			}

			public function dispatch(object $message, array $stamps = []): \Symfony\Component\Messenger\Envelope
			{
				if ($message instanceof \iikiti\Extension\EcommerceSubscriptions\Message\ProcessSubscriptionDunningAttemptMessage) {
					$this->dispatched[] = $message->subscriptionId;
				}

				return new \Symfony\Component\Messenger\Envelope($message, $stamps);
			}
		};

		$task = new \iikiti\Extension\EcommerceSubscriptions\Scheduler\ProcessSubscriptionDunningTask($this->em, $bus);
		$task();

		$skewedPos = array_search((int) $skewedGraceSub->getId(), $dispatched, true);
		$hardPos = array_search((int) $hardSub->getId(), $dispatched, true);
		$softPos = array_search((int) $softSub->getId(), $dispatched, true);
		self::assertNotFalse($skewedPos);
		self::assertNotFalse($hardPos);
		self::assertNotFalse($softPos);
		self::assertLessThan($hardPos, $skewedPos, 'Older expired-grace row with future nextRetryAt must not be pushed behind newer rows.');
		self::assertLessThan($softPos, $hardPos, 'Expired hard-decline subscription must not be pushed behind newer retries (NULLS LAST).');

		// Non-transient skip (unregistered gateway) clears nextRetryAt so it cannot pin the global batch.
		$skipSub = new Subscription($siteId, 4, (int) $plan->getId(), 'unregistered_gw_'.$suffix, $now->modify('-1 month'), $now->modify('-1 day'));
		$skipSub->setState(Subscription::STATE_PAST_DUE);
		$skipSub->setDunningStatus(Subscription::DUNNING_IN_PROGRESS);
		$skipSub->setNextRetryAt($now->modify('-10 minutes'));
		$skipSub->setGracePeriodEndsAt($now->modify('+5 days'));
		$this->em->persist($skipSub);
		$this->em->flush();

		/** @var SubscriptionDunningService $dunning */
		$dunning = self::getContainer()->get(SubscriptionDunningService::class);
		$skipOutcome = $dunning->attemptRetry($siteId, (int) $skipSub->getId(), SubscriptionDunningAttempt::SOURCE_SCHEDULER);
		self::assertSame('skipped', $skipOutcome->action);
		$this->em->refresh($skipSub);
		self::assertNull($skipSub->getNextRetryAt());
		unset($suffix);
	}
}
