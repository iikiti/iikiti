<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartRecovery;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: OrderPlacedEvent::class)]
final class OrderPlacedRecoveryListener
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	public function __invoke(OrderPlacedEvent $event): void
	{
		if (null === $event->userId) {
			return;
		}

		/** @var list<AbandonedCartRecovery> $recoveries */
		$recoveries = $this->entityManager->createQueryBuilder()->
			select('r')->
			from(AbandonedCartRecovery::class, 'r')->
			where('r.siteId = :siteId AND r.userId = :userId AND r.status IN (:statuses)')->
			setParameter('siteId', $event->siteId)->
			setParameter('userId', $event->userId)->
			setParameter('statuses', [AbandonedCartRecovery::STATUS_PENDING, AbandonedCartRecovery::STATUS_IN_PROGRESS])->
			getQuery()->
			getResult();

		if ([] === $recoveries) {
			return;
		}

		foreach ($recoveries as $recovery) {
			$recovery->markRecovered($event->orderId);
		}
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Marked %d abandoned cart recovery record(s) recovered by order %s', count($recoveries), $event->orderNumber),
			action: 'ecom_ac_recovered',
			objectType: 'ecommerce_abandoned_cart_recoveries',
			objectId: $event->orderId,
			siteId: $event->siteId,
			actorType: 'system',
		);
	}
}
