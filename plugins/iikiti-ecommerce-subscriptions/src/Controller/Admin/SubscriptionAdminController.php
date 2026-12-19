<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Controller\Admin;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningSchedule;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningScheduleStep;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\Mail\EcommerceSubscriptionsEmailSenderProvider;
use iikiti\Extension\EcommerceSubscriptions\Service\DunningScheduleResolver;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceSubscriptionsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/subscriptions')]
final class SubscriptionAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SubscriptionDunningService $dunningService,
		private readonly DunningScheduleResolver $scheduleResolver,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/plans', name: 'api_admin_ecommerce_subscription_plans_list', methods: ['GET'])]
	public function listPlans(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<SubscriptionPlan> $plans */
		$plans = $this->entityManager->getRepository(SubscriptionPlan::class)->findBy(['siteId' => $siteId], ['id' => 'ASC']);

		return $this->privateJson(array_map(static fn (SubscriptionPlan $p): array => [
			'id' => $p->getId(),
			'variantId' => $p->getVariantId(),
			'intervalUnit' => $p->getIntervalUnit(),
			'intervalCount' => $p->getIntervalCount(),
			'billingMode' => $p->getBillingMode(),
			'priceMinor' => $p->getPriceMinor(),
			'currencyCode' => $p->getCurrencyCode(),
			'enabled' => $p->isEnabled(),
			'dunningScheduleId' => $p->getDunningScheduleId(),
		], $plans));
	}

	#[Route('/plans/{id}/dunning-schedule', name: 'api_admin_ecommerce_subscription_plan_dunning_schedule', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function assignPlanDunningSchedule(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$plan instanceof SubscriptionPlan) {
			return $this->privateJson(['error' => 'Subscription plan not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		$rawScheduleId = is_array($payload) ? ($payload['dunningScheduleId'] ?? null) : null;
		$scheduleId = null !== $rawScheduleId && '' !== $rawScheduleId ? (int) $rawScheduleId : null;

		if (null !== $scheduleId) {
			$schedule = $this->entityManager->getRepository(DunningSchedule::class)->findOneBy(['id' => $scheduleId, 'siteId' => $siteId]);
			if (!$schedule instanceof DunningSchedule) {
				return $this->privateJson(['error' => 'Dunning schedule not found.'], Response::HTTP_NOT_FOUND);
			}
		}

		$plan->setDunningScheduleId($scheduleId);
		$this->entityManager->flush();
		$this->scheduleResolver->reset();

		$this->auditRecorder->record(
			sprintf('Updated dunning schedule override for subscription plan #%d', $id),
			'ecom_dunning_schedule_saved',
			'ecommerce_subscription_plan',
			$id,
			['dunning_schedule_id' => $scheduleId],
			siteId: $siteId,
		);

		return $this->privateJson(['planId' => $id, 'dunningScheduleId' => $scheduleId]);
	}

	#[Route('', name: 'api_admin_ecommerce_subscriptions_list', methods: ['GET'])]
	public function listSubscriptions(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$criteria = ['siteId' => $siteId];
		$state = trim($request->query->getString('state'));
		if ('' !== $state) {
			$criteria['state'] = $state;
		}
		$dunningStatus = trim($request->query->getString('dunningStatus'));
		if ('' !== $dunningStatus) {
			$criteria['dunningStatus'] = $dunningStatus;
		}

		/** @var list<Subscription> $subs */
		$subs = $this->entityManager->getRepository(Subscription::class)->findBy($criteria, ['id' => 'DESC'], 100);

		return $this->privateJson(array_map(static fn (Subscription $s): array => [
			'id' => $s->getId(),
			'planId' => $s->getPlanId(),
			'state' => $s->getState(),
			'cancelAtPeriodEnd' => $s->isCancelAtPeriodEnd(),
			'dunningStatus' => $s->getDunningStatus(),
			'dunningAttemptCount' => $s->getDunningAttemptCount(),
			'nextRetryAt' => $s->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'gracePeriodEndsAt' => $s->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'lastFailureType' => $s->getLastFailureType(),
			'lastFailureCode' => $s->getLastFailureCode(),
		], $subs));
	}

	#[Route('/{id}/dunning-attempts', name: 'api_admin_ecommerce_subscription_dunning_attempts', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function listDunningAttempts(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$sub instanceof Subscription) {
			return $this->privateJson(['error' => 'Subscription not found.'], Response::HTTP_NOT_FOUND);
		}

		/** @var list<SubscriptionDunningAttempt> $attempts */
		$attempts = $this->entityManager->getRepository(SubscriptionDunningAttempt::class)->findBy(
			['siteId' => $siteId, 'subscriptionId' => $id],
			['attemptedAt' => 'DESC'],
			50,
		);

		return $this->privateJson(array_map(static fn (SubscriptionDunningAttempt $a): array => [
			'id' => $a->getId(),
			'attemptNumber' => $a->getAttemptNumber(),
			'source' => $a->getSource(),
			'status' => $a->getStatus(),
			'declineType' => $a->getDeclineType(),
			'declineCode' => $a->getDeclineCode(),
			'failureMessage' => $a->getFailureMessage(),
			'emailSenderKey' => $a->getEmailSenderKey(),
			'emailSentAt' => $a->getEmailSentAt()?->format(\DateTimeInterface::ATOM),
			'attemptedAt' => $a->getAttemptedAt()->format(\DateTimeInterface::ATOM),
		], $attempts));
	}

	#[Route('/{id}/dunning/retry', name: 'api_admin_ecommerce_subscription_dunning_retry', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function retryDunning(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$sub instanceof Subscription) {
			return $this->privateJson(['error' => 'Subscription not found.'], Response::HTTP_NOT_FOUND);
		}

		$outcome = $this->dunningService->attemptRetry($siteId, $id, SubscriptionDunningAttempt::SOURCE_MANUAL);

		return $this->privateJson([
			'action' => $outcome->action,
			'state' => $outcome->state,
			'dunningStatus' => $outcome->dunningStatus,
			'attemptCount' => $outcome->attemptCount,
			'nextRetryAt' => $outcome->nextRetryAt?->format(\DateTimeInterface::ATOM),
			'gracePeriodEndsAt' => $outcome->gracePeriodEndsAt?->format(\DateTimeInterface::ATOM),
			'message' => $outcome->message,
		]);
	}

	#[Route('/{id}/dunning/extend-grace', name: 'api_admin_ecommerce_subscription_dunning_extend_grace', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function extendGrace(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$payload = json_decode($request->getContent(), true);
		$hours = is_array($payload) && isset($payload['hours']) ? (int) $payload['hours'] : 0;
		$reason = is_array($payload) && is_string($payload['reason'] ?? null) ? $payload['reason'] : null;

		$now = new \DateTimeImmutable();
		$newEnd = null;
		if (is_array($payload) && is_string($payload['gracePeriodEndsAt'] ?? null) && '' !== trim($payload['gracePeriodEndsAt'])) {
			try {
				$newEnd = new \DateTimeImmutable(trim($payload['gracePeriodEndsAt']));
			} catch (\Throwable) {
				return $this->privateJson(['error' => 'Invalid gracePeriodEndsAt timestamp.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		} elseif ($hours > 0) {
			$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
			if (!$sub instanceof Subscription) {
				return $this->privateJson(['error' => 'Subscription not found.'], Response::HTTP_NOT_FOUND);
			}
			$base = null !== $sub->getGracePeriodEndsAt() && $sub->getGracePeriodEndsAt() > $now ?
				$sub->getGracePeriodEndsAt() :
				$now;
			$newEnd = $base->modify(sprintf('+%d hours', min(2160, $hours)));
			$maxEnd = $now->modify('+90 days');
			if ($newEnd > $maxEnd) {
				$newEnd = $maxEnd;
			}
		} else {
			return $this->privateJson(['error' => 'Provide either hours (>0) or gracePeriodEndsAt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$sub = $this->dunningService->extendGracePeriod($siteId, $id, $newEnd, $reason, $now);
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->privateJson([
			'id' => $sub->getId(),
			'state' => $sub->getState(),
			'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $sub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
		]);
	}

	#[Route('/{id}/dunning/exhaust', name: 'api_admin_ecommerce_subscription_dunning_exhaust', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function exhaustDunning(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		try {
			$outcome = $this->dunningService->forceExhaust($siteId, $id);
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
		}

		return $this->privateJson([
			'action' => $outcome->action,
			'state' => $outcome->state,
			'dunningStatus' => $outcome->dunningStatus,
		]);
	}

	#[Route('/dunning-schedules', name: 'api_admin_ecommerce_dunning_schedules_list', methods: ['GET'])]
	public function listSchedules(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<DunningSchedule> $schedules */
		$schedules = $this->entityManager->getRepository(DunningSchedule::class)->findBy(['siteId' => $siteId], ['isDefault' => 'DESC', 'id' => 'ASC']);

		$stepsBySchedule = [];
		if ([] !== $schedules) {
			$ids = array_values(array_filter(array_map(static fn (DunningSchedule $s): ?int => $s->getId(), $schedules), static fn (?int $id): bool => null !== $id));
			/** @var list<DunningScheduleStep> $allSteps */
			$allSteps = $this->entityManager->getRepository(DunningScheduleStep::class)->findBy(
				['siteId' => $siteId, 'scheduleId' => $ids],
				['stepNumber' => 'ASC'],
			);
			foreach ($allSteps as $step) {
				$stepsBySchedule[$step->getScheduleId()][] = [
					'stepNumber' => $step->getStepNumber(),
					'delayHours' => $step->getDelayHours(),
					'emailSenderKey' => $step->getEmailSenderKey(),
					'subjectOverride' => $step->getSubjectOverride(),
					'sendCardUpdateLink' => $step->shouldSendCardUpdateLink(),
				];
			}
		}

		return $this->privateJson(array_map(static fn (DunningSchedule $s): array => [
			'id' => $s->getId(),
			'name' => $s->getName(),
			'isDefault' => $s->isDefault(),
			'enabled' => $s->isEnabled(),
			'gracePeriodHours' => $s->getGracePeriodHours(),
			'exhaustionAction' => $s->getExhaustionAction(),
			'hardDeclinePolicy' => $s->getHardDeclinePolicy(),
			'smartRetryEnabled' => $s->isSmartRetryEnabled(),
			'quietHoursStart' => $s->getQuietHoursStart(),
			'quietHoursEnd' => $s->getQuietHoursEnd(),
			'steps' => $stepsBySchedule[(int) $s->getId()] ?? [],
		], $schedules));
	}

	#[Route('/dunning-schedules', name: 'api_admin_ecommerce_dunning_schedules_create', methods: ['POST'])]
	public function createSchedule(Request $request): JsonResponse
	{
		return $this->upsertSchedule(null, $request);
	}

	#[Route('/dunning-schedules/{id}', name: 'api_admin_ecommerce_dunning_schedules_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function updateSchedule(int $id, Request $request): JsonResponse
	{
		return $this->upsertSchedule($id, $request);
	}

	#[Route('/dunning-schedules/{id}', name: 'api_admin_ecommerce_dunning_schedules_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function deleteSchedule(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$schedule = $this->entityManager->getRepository(DunningSchedule::class)->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$schedule instanceof DunningSchedule) {
			return $this->privateJson(['error' => 'Dunning schedule not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->entityManager->remove($schedule);
		$this->entityManager->flush();
		$this->scheduleResolver->reset();

		$this->auditRecorder->record(
			sprintf('Deleted dunning schedule #%d (%s)', $id, $schedule->getName()),
			'ecom_dunning_schedule_deleted',
			'ecommerce_subscription_dunning_schedule',
			$id,
			[],
			siteId: $siteId,
		);

		return $this->privateJson(['deleted' => true, 'id' => $id]);
	}

	private function upsertSchedule(?int $scheduleId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$steps = $this->validateSteps($payload['steps'] ?? []);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$schedule = $this->entityManager->wrapInTransaction(function () use ($siteId, $scheduleId, $payload, $steps): DunningSchedule {
				$makeDefaultRequested = (bool) ($payload['isDefault'] ?? false);
				if ($makeDefaultRequested) {
					$conn = $this->entityManager->getConnection();
					if ($conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
						$conn->executeStatement(
							'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
							['lockKey' => sprintf('ecom_dunning_sched:%d', $siteId)],
						);
					}
				}

				if (null === $scheduleId) {
					$name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
					$schedule = new DunningSchedule($siteId, $name);
					$this->entityManager->persist($schedule);
				} else {
					$schedule = $this->entityManager->getRepository(DunningSchedule::class)->findOneBy(['id' => $scheduleId, 'siteId' => $siteId]);
					if (!$schedule instanceof DunningSchedule) {
						throw new \OutOfBoundsException('Dunning schedule not found.');
					}
					if (is_string($payload['name'] ?? null)) {
						$schedule->setName($payload['name']);
					}
				}

				if (isset($payload['enabled'])) {
					$schedule->setEnabled((bool) $payload['enabled']);
				}
				if (isset($payload['gracePeriodHours'])) {
					$schedule->setGracePeriodHours((int) $payload['gracePeriodHours']);
				}
				if (is_string($payload['exhaustionAction'] ?? null)) {
					$schedule->setExhaustionAction($payload['exhaustionAction']);
				}
				if (is_string($payload['hardDeclinePolicy'] ?? null)) {
					$schedule->setHardDeclinePolicy($payload['hardDeclinePolicy']);
				}
				if (isset($payload['smartRetryEnabled'])) {
					$schedule->setSmartRetryEnabled((bool) $payload['smartRetryEnabled']);
				}
				if (array_key_exists('quietHoursStart', $payload) || array_key_exists('quietHoursEnd', $payload)) {
					$qStart = array_key_exists('quietHoursStart', $payload) ?
						(null !== $payload['quietHoursStart'] && '' !== $payload['quietHoursStart'] ? (int) $payload['quietHoursStart'] : null) :
						$schedule->getQuietHoursStart();
					$qEnd = array_key_exists('quietHoursEnd', $payload) ?
						(null !== $payload['quietHoursEnd'] && '' !== $payload['quietHoursEnd'] ? (int) $payload['quietHoursEnd'] : null) :
						$schedule->getQuietHoursEnd();
					$schedule->setQuietHours($qStart, $qEnd);
				}

				$makeDefault = (bool) ($payload['isDefault'] ?? $schedule->isDefault());
				if ($makeDefault) {
					$qb = $this->entityManager->createQueryBuilder()->
						update(DunningSchedule::class, 'd')->
						set('d.isDefault', ':false')->
						where('d.siteId = :siteId AND d.isDefault = TRUE')->
						setParameter('false', false)->
						setParameter('siteId', $siteId);
					if (null !== $scheduleId) {
						$qb->andWhere('d.id != :currentId')->setParameter('currentId', $scheduleId);
					}
					$qb->getQuery()->execute();
				}
				$schedule->setIsDefault($makeDefault);
				$this->entityManager->flush();

				$savedId = (int) $schedule->getId();
				$this->entityManager->createQueryBuilder()->
					delete(DunningScheduleStep::class, 's')->
					where('s.siteId = :siteId AND s.scheduleId = :schedId')->
					setParameter('siteId', $siteId)->
					setParameter('schedId', $savedId)->
					getQuery()->
					execute();

				foreach ($steps as $stepData) {
					$this->entityManager->persist(new DunningScheduleStep(
						siteId: $siteId,
						scheduleId: $savedId,
						stepNumber: $stepData['stepNumber'],
						delayHours: $stepData['delayHours'],
						emailSenderKey: $stepData['emailSenderKey'],
						subjectOverride: $stepData['subjectOverride'],
						sendCardUpdateLink: $stepData['sendCardUpdateLink'],
					));
				}
				$this->entityManager->flush();

				return $schedule;
			});
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return $this->privateJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->scheduleResolver->reset();
		$this->auditRecorder->record(
			sprintf('Saved dunning schedule #%d (%s)', (int) $schedule->getId(), $schedule->getName()),
			'ecom_dunning_schedule_saved',
			'ecommerce_subscription_dunning_schedule',
			$schedule->getId(),
			['is_default' => $schedule->isDefault(), 'step_count' => \count($steps)],
			siteId: $siteId,
		);

		return $this->privateJson([
			'id' => $schedule->getId(),
			'name' => $schedule->getName(),
			'isDefault' => $schedule->isDefault(),
			'enabled' => $schedule->isEnabled(),
			'gracePeriodHours' => $schedule->getGracePeriodHours(),
			'exhaustionAction' => $schedule->getExhaustionAction(),
			'hardDeclinePolicy' => $schedule->getHardDeclinePolicy(),
			'smartRetryEnabled' => $schedule->isSmartRetryEnabled(),
			'quietHoursStart' => $schedule->getQuietHoursStart(),
			'quietHoursEnd' => $schedule->getQuietHoursEnd(),
			'steps' => $steps,
		], null === $scheduleId ? Response::HTTP_CREATED : Response::HTTP_OK);
	}

	/**
	 * @return list<array{stepNumber: int, delayHours: int, emailSenderKey: string|null, subjectOverride: string|null, sendCardUpdateLink: bool}>
	 */
	private function validateSteps(mixed $rawSteps): array
	{
		if (!is_array($rawSteps) || [] === $rawSteps) {
			throw new \InvalidArgumentException('At least one retry step is required.');
		}
		if (\count($rawSteps) > 10) {
			throw new \InvalidArgumentException('A dunning schedule may define at most 10 steps.');
		}

		$normalized = [];
		$prevDelay = 0;
		$index = 1;
		foreach ($rawSteps as $row) {
			if (!is_array($row)) {
				throw new \InvalidArgumentException('Each retry step must be an object.');
			}
			$delay = (int) ($row['delayHours'] ?? 0);
			if ($delay < 1 || $delay > 2160) {
				throw new \InvalidArgumentException('Each step delayHours must be between 1 and 2160.');
			}
			if ($delay <= $prevDelay) {
				throw new \InvalidArgumentException('Retry step delayHours must be strictly ascending.');
			}
			$prevDelay = $delay;

			$senderKey = is_string($row['emailSenderKey'] ?? null) && '' !== trim($row['emailSenderKey']) ?
				trim($row['emailSenderKey']) :
				null;
			if (null !== $senderKey && !in_array($senderKey, EcommerceSubscriptionsEmailSenderProvider::DUNNING_ALLOWED_SENDERS, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported dunning email sender key "%s".', $senderKey));
			}

			$subjectOverride = is_string($row['subjectOverride'] ?? null) && '' !== trim($row['subjectOverride']) ?
				mb_substr(trim($row['subjectOverride']), 0, 191) :
				null;
			if (null !== $subjectOverride && false !== stripos($subjectOverride, 'cardUpdateUrl')) {
				throw new \InvalidArgumentException('Email subject overrides cannot include cardUpdateUrl.');
			}

			$normalized[] = [
				'stepNumber' => $index++,
				'delayHours' => $delay,
				'emailSenderKey' => $senderKey,
				'subjectOverride' => $subjectOverride,
				'sendCardUpdateLink' => (bool) ($row['sendCardUpdateLink'] ?? true),
			];
		}

		return $normalized;
	}

	/**
	 * @param array<mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}
}
