<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Message\ProcessSubscriptionRenewalMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('15 minutes', schedule: 'default')]
final class SubscriptionRenewalTask
{
	private const int BATCH_SIZE = 50;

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
			from(Subscription::class, 's')->
			where('s.state IN (:states) AND s.currentPeriodEnd <= :now')->
			setParameter('states', [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING])->
			setParameter('now', $now)->
			orderBy('s.currentPeriodEnd', 'ASC')->
			addOrderBy('s.id', 'ASC')->
			setMaxResults(self::BATCH_SIZE)->
			getQuery()->
			getResult();

		foreach ($due as $subscription) {
			if (null === $subscription->getId()) {
				continue;
			}
			$this->messageBus->dispatch(new ProcessSubscriptionRenewalMessage(
				siteId: $subscription->getSiteId(),
				subscriptionId: $subscription->getId(),
			));
		}
	}
}
