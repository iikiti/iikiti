<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartRecovery;
use iikiti\Extension\EcommerceAbandonedCart\Message\SendAbandonedCartReminderMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('15 minutes', schedule: 'default')]
final class DetectAbandonedCartsTask
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(): void
	{
		$now = new \DateTimeImmutable();

		/** @var list<AbandonedCartRecovery> $due */
		$due = $this->entityManager->createQueryBuilder()->
			select('r')->
			from(AbandonedCartRecovery::class, 'r')->
			where('r.consentGranted = TRUE AND r.status IN (:statuses) AND r.nextSendAt IS NOT NULL AND r.nextSendAt <= :now')->
			setParameter('statuses', [AbandonedCartRecovery::STATUS_PENDING, AbandonedCartRecovery::STATUS_IN_PROGRESS])->
			setParameter('now', $now)->
			setMaxResults(200)->
			getQuery()->
			getResult();

		foreach ($due as $recovery) {
			if (null === $recovery->getId()) {
				continue;
			}
			$this->messageBus->dispatch(new SendAbandonedCartReminderMessage(
				siteId: $recovery->getSiteId(),
				recoveryId: $recovery->getId(),
				stepNumber: $recovery->getLastStepSent() + 1,
			));
		}
	}
}
