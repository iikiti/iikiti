<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingLabel;
use iikiti\Extension\EcommerceShippingCarriers\Service\ShippingLabelStorage;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 day', schedule: 'default')]
final readonly class PurgeExpiredLabelsTask
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ShippingLabelStorage $labelStorage,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function __invoke(): int
	{
		$now = new \DateTimeImmutable();
		$qb = $this->entityManager->createQueryBuilder();
		/** @var list<ShippingLabel> $labels */
		$labels = $qb->select('l')->
			from(ShippingLabel::class, 'l')->
			where('l.storagePath IS NOT NULL')->
			andWhere('l.expiresAt IS NOT NULL')->
			andWhere('l.expiresAt < :now')->
			setParameter('now', $now)->
			setMaxResults(500)->
			getQuery()->
			getResult();

		$purged = 0;
		foreach ($labels as $label) {
			$path = $label->getStoragePath();
			if (null !== $path && '' !== $path) {
				$this->labelStorage->delete($path);
			}
			$label->setStoragePath(null);
			$label->setSha256Hash(null);
			++$purged;
		}
		if ($purged > 0) {
			$this->entityManager->flush();
			$this->auditRecorder->record(
				summary: sprintf('Purged %d expired shipping label file(s).', $purged),
				action: 'shipping_label_voided',
				objectType: 'ecommerce_shipping_labels',
				actorType: 'system',
				siteId: 0,
			);
		}

		return $purged;
	}
}
