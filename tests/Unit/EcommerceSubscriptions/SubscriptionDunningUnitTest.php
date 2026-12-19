<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\EcommerceSubscriptions;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\EmailSendResult;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommercePayments\Controller\Api\PaymentWebhookController;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionCardUpdateToken;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Event\SubscriptionLifecycleEvent;
use iikiti\Extension\EcommerceSubscriptions\EventSubscriber\SubscriptionEmailSubscriber;
use iikiti\Extension\EcommerceSubscriptions\Mail\EcommerceSubscriptionsEmailSenderProvider;
use iikiti\Extension\EcommerceSubscriptions\Service\DeclineClassifier;
use iikiti\Extension\EcommerceSubscriptions\Service\DunningScheduleData;
use iikiti\Extension\EcommerceSubscriptions\Service\SmartRetryScheduler;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateTokenService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionEntitlementService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionManagementService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionPeriodCalculator;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionProrationService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class SubscriptionDunningUnitTest extends TestCase
{
	public function testDeclineClassifierCategorizesHardSoftAndUnknownFailSafe(): void
	{
		$classifier = new DeclineClassifier();

		self::assertSame(DeclineClassifier::HARD, $classifier->classify('lost_card'));
		self::assertSame(DeclineClassifier::HARD, $classifier->classify('STOLEN_CARD'));
		self::assertSame(DeclineClassifier::HARD, $classifier->classify('expired_card'));
		self::assertSame(DeclineClassifier::SOFT, $classifier->classify('insufficient_funds'));
		self::assertSame(DeclineClassifier::SOFT, $classifier->classify('processing_error'));
		self::assertSame(DeclineClassifier::SOFT, $classifier->classify('some_unknown_gateway_code'));
		self::assertSame(DeclineClassifier::SOFT, $classifier->classify(null));
		self::assertSame(DeclineClassifier::HARD, $classifier->classify('insufficient_funds', DeclineClassifier::HARD));
	}

	public function testSmartRetrySchedulerAppliesDeterministicJitterWeekendShiftQuietHoursAndGraceCap(): void
	{
		$scheduler = new SmartRetryScheduler();
		$started = new \DateTimeImmutable('2026-12-18 10:00:00', new \DateTimeZone('UTC')); // Friday
		$grace = $started->modify('+14 days');
		$schedule = DunningScheduleData::builtinDefault();

		// Step 1 (+24h) lands on Saturday; smart retry shifts soft decline to Monday 14:xx UTC.
		$first = $scheduler->computeNextRetryAt($schedule, $started, $grace, 42, 1, $started, DeclineClassifier::SOFT);
		self::assertNotNull($first);
		self::assertSame('1', $first->format('N')); // Monday
		self::assertSame('14', $first->format('H'));

		// Deterministic across repeated invocations.
		$firstAgain = $scheduler->computeNextRetryAt($schedule, $started, $grace, 42, 1, $started, DeclineClassifier::SOFT);
		self::assertEquals($first, $firstAgain);

		// Hard upper bound: grace_period_ends_at before step delay returns null.
		$shortGrace = $started->modify('+12 hours');
		self::assertNull($scheduler->computeNextRetryAt($schedule, $started, $shortGrace, 42, 1, $started, DeclineClassifier::SOFT));

		// Quiet hours avoidance (UTC 22..06).
		$quietSchedule = new DunningScheduleData(
			scheduleId: 1,
			name: 'Quiet',
			gracePeriodHours: 336,
			exhaustionAction: 'expire',
			hardDeclinePolicy: 'skip_retries_keep_grace',
			smartRetryEnabled: true,
			quietHoursStart: 22,
			quietHoursEnd: 6,
			steps: [
				['stepNumber' => 1, 'delayHours' => 12, 'emailSenderKey' => null, 'subjectOverride' => null, 'sendCardUpdateLink' => true],
			],
		);
		$nightStart = new \DateTimeImmutable('2026-12-15 11:00:00', new \DateTimeZone('UTC')); // Tuesday +12h = 23:xx
		$shifted = $scheduler->computeNextRetryAt($quietSchedule, $nightStart, $nightStart->modify('+5 days'), 7, 1, $nightStart);
		self::assertNotNull($shifted);
		self::assertSame(6, (int) $shifted->format('G'));
	}

	public function testPeriodCalculatorAdvancesPastNowForShortIntervals(): void
	{
		$calc = new SubscriptionPeriodCalculator();
		$prevEnd = new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC'));
		$now = new \DateTimeImmutable('2026-12-19 12:00:00', new \DateTimeZone('UTC'));

		$period = $calc->advancePastNow($prevEnd, 'week', 1, $now);
		self::assertGreaterThan($now, $period['end']);
		self::assertLessThanOrEqual($now, $period['start']);
	}

	public function testCardUpdateTokenServiceStoresOnlyHmacHashAndEnforcesScope(): void
	{
		$stored = null;
		$repo = $this->createStub(EntityRepository::class);
		$repo->method('findOneBy')->willReturnCallback(static function (array $criteria) use (&$stored): ?SubscriptionCardUpdateToken {
			if (null === $stored) {
				return null;
			}

			return ($criteria['tokenHash'] ?? null) === $stored->getTokenHash() ? $stored : null;
		});

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('persist')->willReturnCallback(static function (object $entity) use (&$stored): void {
			if ($entity instanceof SubscriptionCardUpdateToken) {
				$stored = $entity;
			}
		});
		$em->method('getRepository')->willReturn($repo);

		$service = new SubscriptionCardUpdateTokenService($em, 'test-secret-key-for-hmac');
		$now = new \DateTimeImmutable('2026-12-19 12:00:00', new \DateTimeZone('UTC'));
		$sub = new Subscription(1, 55, 9, 'stripe', $now->modify('-1 month'), $now);
		$sub->setGracePeriodEndsAt($now->modify('+5 days'));
		$ref = new \ReflectionProperty(Subscription::class, 'id');
		$ref->setValue($sub, 101);

		$minted = $service->mint($sub, $now);
		self::assertNotNull($stored);
		self::assertNotSame($minted['rawToken'], $stored->getTokenHash());
		self::assertSame(64, strlen($stored->getTokenHash()));

		// Valid lookup
		self::assertSame($stored, $service->verify($minted['rawToken'], 1, 55, 101, $now));
		// Wrong site, wrong user, wrong subscription, expired, revoked, used all fail closed.
		self::assertNull($service->verify($minted['rawToken'], 2, 55, 101, $now));
		self::assertNull($service->verify($minted['rawToken'], 1, 99, 101, $now));
		self::assertNull($service->verify($minted['rawToken'], 1, 55, 999, $now));
		self::assertNull($service->verify($minted['rawToken'], 1, 55, 101, $now->modify('+10 days')));

		$stored->markUsed($now);
		self::assertNull($service->verify($minted['rawToken'], 1, 55, 101, $now));
	}

	public function testSubscriptionEmailSubscriberDisablesTrackingAndInterpolatesSubjectOverride(): void
	{
		$captured = null;
		$sender = new class($captured) implements EmailSenderInterface {
			public function __construct(private ?OutboundEmail &$captured)
			{
			}

			public function send(OutboundEmail $email): EmailSendResult
			{
				$this->captured = $email;

				return EmailSendResult::queued('1');
			}
		};

		$subscriber = new SubscriptionEmailSubscriber($sender);
		$subscriber->onLifecycleEvent(new SubscriptionLifecycleEvent(
			siteId: 1,
			subscriptionId: 42,
			eventType: SubscriptionLifecycleEvent::EVENT_RENEWAL_FAILED,
			customerEmail: 'customer@example.com',
			context: [
				'cycleId' => 7,
				'attemptNumber' => 1,
				'planName' => 'Pro Monthly',
				'cardUpdateToken' => 'secret-tok-123',
				'subjectOverride' => 'Urgent: renew {{ planName }} {{ cardUpdateUrl }}',
			],
		));

		self::assertInstanceOf(OutboundEmail::class, $captured);
		self::assertSame(EcommerceSubscriptionsEmailSenderProvider::RENEWAL_FAILED, $captured->senderKey);
		self::assertSame('sub_dunning:42:cycle:7:step:1:ecommerce.subscription_renewal_failed', $captured->idempotencyKey);
		self::assertNull($captured->links);
		self::assertSame('', $captured->trackingBaseUrl);
		// cardUpdateUrl must never be interpolated into subject lines.
		self::assertStringNotContainsString('secret-tok-123', (string) $captured->subjectOverride);
		self::assertStringContainsString('Pro Monthly', (string) $captured->subjectOverride);
		self::assertArrayNotHasKey('cardUpdateToken', $captured->context);
		self::assertArrayNotHasKey('subjectOverride', $captured->context);
		// Without canonical HTTPS domain, omit cardUpdateUrl rather than emitting a broken relative path.
		self::assertSame('', $captured->context['cardUpdateUrl']);
	}

	public function testDefaultScheduleStep4FitsInsideGraceWindowEvenAfterWeekendShift(): void
	{
		$schedule = DunningScheduleData::builtinDefault();
		self::assertSame(360, $schedule->gracePeriodHours);
		$scheduler = new SmartRetryScheduler();

		// Check all 7 days of week start to prove Step 4 never gets dropped by jitter/weekend shift.
		for ($day = 0; $day < 7; ++$day) {
			$started = new \DateTimeImmutable('2026-12-14 23:00:00', new \DateTimeZone('UTC'))->modify(sprintf('+%d days', $day));
			$grace = $started->modify(sprintf('+%d hours', $schedule->gracePeriodHours));
			$next = $scheduler->computeNextRetryAt($schedule, $started, $grace, 42, 4, $started, DeclineClassifier::SOFT);
			self::assertNotNull($next, sprintf('Step 4 dropped for start day %s', $started->format('D')));
			self::assertLessThanOrEqual($grace, $next);
		}
	}

	public function testPipelineActionHandlersUseIsActiveForSiteAndSkipMissingSites(): void
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('find')->willReturn(null);

		$registry = $this->createStub(\iikiti\CMS\Plugin\PluginRegistry::class);
		$siteRegistry = new \ReflectionClass(\iikiti\CMS\Registry\SiteRegistry::class)->newInstanceWithoutConstructor();
		$checker = new \iikiti\CMS\Plugin\PluginActivationChecker($registry, $siteRegistry);

		$dunning = new \ReflectionClass(\iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService::class)->newInstanceWithoutConstructor();
		$ctx = new \iikiti\CMS\Pipeline\Model\PipelineNodeContext(
			siteId: 1,
			nodeId: 'n1',
			nodeKey: 'retry',
			executionMode: \iikiti\CMS\Pipeline\Model\PipelineExecutionMode::ASYNC,
			inputs: ['subscription_id' => 9],
		);

		$retryHandler = new \iikiti\Extension\EcommerceSubscriptions\Pipeline\RetryDunningActionHandler($em, $checker, $dunning);
		self::assertSame('skipped_inactive', $retryHandler->execute($ctx)->outputs['action'] ?? null);

		$extendHandler = new \iikiti\Extension\EcommerceSubscriptions\Pipeline\ExtendGraceActionHandler($em, $checker, $dunning);
		self::assertFalse($extendHandler->execute($ctx)->outputs['extended'] ?? true);
	}

	public function testWebhookExtractSafeSummaryDropsSensitiveFields(): void
	{
		$summary = PaymentWebhookController::extractSafeSummary([
			'data' => [
				'object' => [
					'id' => 'in_123',
					'subscription' => 'sub_abc',
					'payment_intent' => 'pi_999',
					'customer_email' => 'secret@example.com',
					'card_number' => '4242424242424242',
					'last_payment_error' => [
						'decline_code' => 'insufficient_funds',
						'message' => "Insufficient\x00 funds",
					],
				],
			],
		]);

		self::assertSame([
			'externalSubscriptionId' => 'sub_abc',
			'gatewayReference' => 'pi_999',
			'failureCode' => 'insufficient_funds',
			'failureMessage' => 'Insufficient funds',
		], $summary);
	}

	public function testResumeGuardBlocksExhaustedPausedSubscriptionsAndHidesAction(): void
	{
		$now = new \DateTimeImmutable();
		$sub = new Subscription(1, 55, 9, 'stripe', $now->modify('-1 month'), $now->modify('-1 day'));
		$sub->setState(Subscription::STATE_PAUSED);
		$sub->setDunningStatus(Subscription::DUNNING_EXHAUSTED);
		$sub->setActiveCycleId(77);

		$subRepo = $this->createStub(EntityRepository::class);
		$subRepo->method('findOneBy')->willReturn($sub);
		$subRepo->method('findBy')->willReturn([$sub]);

		$planRepo = $this->createStub(EntityRepository::class);
		$planRepo->method('findBy')->willReturn([]);

		$em = $this->createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturnCallback(static fn (string $class) => Subscription::class === $class ? $subRepo : $planRepo);
		$em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn());

		$wf = $this->createStub(WorkflowInterface::class);
		$wf->method('can')->willReturn(true);

		$audit = $this->createStub(AuditRecorder::class);
		$dispatcher = $this->createStub(EventDispatcherInterface::class);

		$service = new SubscriptionManagementService(
			$em,
			$wf,
			new SubscriptionProrationService(),
			new SubscriptionEntitlementService($em),
			$audit,
			$dispatcher,
		);

		$listed = $service->listForUser(1, 55);
		self::assertFalse($listed[0]['allowedActions']['resume']);
		self::assertTrue($listed[0]['allowedActions']['updatePayment']);
		self::assertTrue($listed[0]['allowedActions']['retryPayment']);

		$this->expectException(\DomainException::class);
		$this->expectExceptionMessage('Payment recovery is required');
		$service->resume(1, 55, 101);
	}

	public function testSanitizeMessageStripsControlCharsAndTruncates(): void
	{
		$dirty = "Card\r\ndeclined\x00 ".str_repeat('x', 300);
		$clean = SubscriptionDunningAttempt::sanitizeMessage($dirty);
		self::assertNotNull($clean);
		self::assertSame(255, mb_strlen($clean));
		self::assertStringNotContainsString("\n", $clean);
		self::assertStringNotContainsString("\x00", $clean);
	}

	public function testSubscriptionEntitlementFlagsMatchGraceWindow(): void
	{
		$now = new \DateTimeImmutable('2026-12-19 12:00:00', new \DateTimeZone('UTC'));
		$sub = new Subscription(1, 10, 1, 'stripe', $now->modify('-1 month'), $now->modify('-1 day'));
		$sub->setState(Subscription::STATE_PAST_DUE);

		self::assertFalse($sub->isEntitled($now));

		$sub->setGracePeriodEndsAt($now->modify('+3 days'));
		self::assertTrue($sub->isEntitled($now));

		$sub->setGracePeriodEndsAt($now->modify('-1 second'));
		self::assertFalse($sub->isEntitled($now));
	}
}
