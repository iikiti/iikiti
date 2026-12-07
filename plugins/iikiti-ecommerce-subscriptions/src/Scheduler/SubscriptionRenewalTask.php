<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('15 minutes', schedule: 'default')]
final class SubscriptionRenewalTask
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function __invoke(): void
	{
		$now = new \DateTimeImmutable();

		/** @var list<Subscription> $due */
		$due = $this->entityManager->createQueryBuilder()->
			select('s')->
			from(Subscription::class, 's')->
			where('s.state = :state AND s.currentPeriodEnd <= :now')->
			setParameter('state', 'active')->
			setParameter('now', $now)->
			setMaxResults(50)->
			getQuery()->
			getResult();

		// Renewal processing hooks into RecurringBillingGatewayInterface per gateway billing authority.
		unset($due);
	}
}
