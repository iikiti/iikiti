<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningSchedule;
use iikiti\Extension\EcommerceSubscriptions\Entity\DunningScheduleStep;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves the effective dunning schedule: snapshotted subscription schedule
 * -> plan override -> site default -> built-in fail-safe default.
 */
final class DunningScheduleResolver implements ResetInterface
{
	/** @var array<string, DunningScheduleData> */
	private array $memo = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function resolveForSubscription(Subscription $subscription, ?SubscriptionPlan $plan = null): DunningScheduleData
	{
		$siteId = $subscription->getSiteId();
		$snapshotId = $subscription->getDunningScheduleId();
		if (null !== $snapshotId && $snapshotId > 0) {
			$byId = $this->loadSchedule($siteId, $snapshotId, requireEnabled: false);
			if (null !== $byId) {
				return $byId;
			}
		}

		$resolvedPlan = $plan ?? $this->entityManager->getRepository(SubscriptionPlan::class)->find($subscription->getPlanId());
		if ($resolvedPlan instanceof SubscriptionPlan && $resolvedPlan->getSiteId() === $siteId) {
			$planScheduleId = $resolvedPlan->getDunningScheduleId();
			if (null !== $planScheduleId && $planScheduleId > 0) {
				$byPlan = $this->loadSchedule($siteId, $planScheduleId, requireEnabled: true);
				if (null !== $byPlan) {
					return $byPlan;
				}
			}
		}

		return $this->resolveSiteDefault($siteId);
	}

	public function resolveSiteDefault(int $siteId): DunningScheduleData
	{
		$key = sprintf('default:%d', $siteId);
		if (isset($this->memo[$key])) {
			return $this->memo[$key];
		}

		$schedule = $this->entityManager->getRepository(DunningSchedule::class)->findOneBy([
			'siteId' => $siteId,
			'isDefault' => true,
			'enabled' => true,
		]);
		if (!$schedule instanceof DunningSchedule || null === $schedule->getId()) {
			return $this->memo[$key] = DunningScheduleData::builtinDefault();
		}

		return $this->memo[$key] = $this->hydrate($schedule);
	}

	public function loadSchedule(int $siteId, int $scheduleId, bool $requireEnabled = true): ?DunningScheduleData
	{
		$key = sprintf('id:%d:%d:%d', $siteId, $scheduleId, $requireEnabled ? 1 : 0);
		if (isset($this->memo[$key])) {
			return $this->memo[$key];
		}

		$criteria = ['id' => $scheduleId, 'siteId' => $siteId];
		if ($requireEnabled) {
			$criteria['enabled'] = true;
		}
		$schedule = $this->entityManager->getRepository(DunningSchedule::class)->findOneBy($criteria);
		if (!$schedule instanceof DunningSchedule || null === $schedule->getId()) {
			return null;
		}

		return $this->memo[$key] = $this->hydrate($schedule);
	}

	public function reset(): void
	{
		$this->memo = [];
	}

	private function hydrate(DunningSchedule $schedule): DunningScheduleData
	{
		$scheduleId = (int) $schedule->getId();
		/** @var list<DunningScheduleStep> $stepEntities */
		$stepEntities = $this->entityManager->getRepository(DunningScheduleStep::class)->findBy(
			['siteId' => $schedule->getSiteId(), 'scheduleId' => $scheduleId],
			['stepNumber' => 'ASC'],
		);

		$steps = [];
		foreach ($stepEntities as $step) {
			$steps[] = [
				'stepNumber' => $step->getStepNumber(),
				'delayHours' => $step->getDelayHours(),
				'emailSenderKey' => $step->getEmailSenderKey(),
				'subjectOverride' => $step->getSubjectOverride(),
				'sendCardUpdateLink' => $step->shouldSendCardUpdateLink(),
			];
		}

		if ([] === $steps) {
			$steps = DunningScheduleData::builtinDefault()->steps;
		}

		return new DunningScheduleData(
			scheduleId: $scheduleId,
			name: $schedule->getName(),
			gracePeriodHours: $schedule->getGracePeriodHours(),
			exhaustionAction: $schedule->getExhaustionAction(),
			hardDeclinePolicy: $schedule->getHardDeclinePolicy(),
			smartRetryEnabled: $schedule->isSmartRetryEnabled(),
			quietHoursStart: $schedule->getQuietHoursStart(),
			quietHoursEnd: $schedule->getQuietHoursEnd(),
			steps: $steps,
		);
	}
}
