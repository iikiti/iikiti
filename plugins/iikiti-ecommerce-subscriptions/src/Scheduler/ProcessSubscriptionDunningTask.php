<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Message\ProcessSubscriptionDunningAttemptMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Enqueues due past_due dunning retries and grace-period exhaustion sweeps.
 */
#[AsPeriodicTask('15 minutes', schedule: 'default')]
final class ProcessSubscriptionDunningTask
{
	private const int BATCH_SIZE = 100;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(): void
	{
		$now = new \DateTimeImmutable();

		/** @var list<Subscription> $due */
		$due = $this->entityManager->createQueryBuilder()->
			select('s')->
			addSelect('CASE WHEN s.gracePeriodEndsAt IS NOT NULL AND s.gracePeriodEndsAt < :now THEN s.gracePeriodEndsAt ELSE COALESCE(s.nextRetryAt, s.gracePeriodEndsAt) END AS HIDDEN dueAt')->
			from(Subscription::class, 's')->
			where('s.state = :state AND s.dunningStatus = :dunningStatus AND ((s.nextRetryAt IS NOT NULL AND s.nextRetryAt <= :now) OR (s.gracePeriodEndsAt IS NOT NULL AND s.gracePeriodEndsAt < :now))')->
			setParameter('state', Subscription::STATE_PAST_DUE)->
			setParameter('dunningStatus', Subscription::DUNNING_IN_PROGRESS)->
			setParameter('now', $now)->
			orderBy('dueAt', 'ASC')->
			addOrderBy('s.id', 'ASC')->
			setMaxResults(self::BATCH_SIZE)->
			getQuery()->
			getResult();

		foreach ($due as $subscription) {
			if (null === $subscription->getId()) {
				continue;
			}
			$this->messageBus->dispatch(new ProcessSubscriptionDunningAttemptMessage(
				siteId: $subscription->getSiteId(),
				subscriptionId: $subscription->getId(),
				source: SubscriptionDunningAttempt::SOURCE_SCHEDULER,
			));
		}
	}
}
