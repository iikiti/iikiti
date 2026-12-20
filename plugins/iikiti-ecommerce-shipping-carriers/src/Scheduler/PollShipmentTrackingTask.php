<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceShipping\Entity\Shipment;
use iikiti\Extension\EcommerceShippingCarriers\Entity\CarrierConfig;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierAdapterRegistry;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierCredentialResolver;
use iikiti\Extension\EcommerceShippingCarriers\Service\TrackingSyncService;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('30 minutes', schedule: 'default')]
final readonly class PollShipmentTrackingTask
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private CarrierAdapterRegistry $adapterRegistry,
		private CarrierCredentialResolver $credentialResolver,
		private TrackingSyncService $trackingSyncService,
	) {
	}

	public function __invoke(?int $siteId = null, int $limit = 100): int
	{
		$qb = $this->entityManager->createQueryBuilder();
		$qb->select('s')->
			from(Shipment::class, 's')->
			where('s.trackingNumber IS NOT NULL')->
			andWhere('s.carrierCode IS NOT NULL')->
			andWhere('s.state NOT IN (:terminal)')->
			setParameter('terminal', [Shipment::STATE_DELIVERED, Shipment::STATE_CANCELLED, Shipment::STATE_RETURNED])->
			setMaxResults(max(1, min(500, $limit)));
		if (null !== $siteId && $siteId > 0) {
			$qb->andWhere('s.siteId = :siteId')->setParameter('siteId', $siteId);
		}

		/** @var list<Shipment> $shipments */
		$shipments = $qb->getQuery()->getResult();
		$updated = 0;

		foreach ($shipments as $shipment) {
			$carrierCode = $shipment->getCarrierCode();
			$trackingNumber = $shipment->getTrackingNumber();
			if (null === $carrierCode || null === $trackingNumber) {
				continue;
			}
			$sId = $shipment->getSiteId();
			$site = $this->credentialResolver->loadSite($sId);
			$adapter = $this->adapterRegistry->get($carrierCode, $site);
			if (null === $adapter || !$adapter->getCapabilities()->trackingPoll) {
				continue;
			}
			$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy([
				'siteId' => $sId,
				'carrierCode' => $carrierCode,
			]);
			if (!$config instanceof CarrierConfig || !$config->isEnabled()) {
				continue;
			}
			$credentials = $this->credentialResolver->resolve($sId, $carrierCode, $config->getEnvironment());
			$update = $adapter->fetchTracking($sId, $trackingNumber, $credentials);
			if (null === $update) {
				continue;
			}
			$event = new ShippingTrackingEvent(
				$sId,
				$carrierCode,
				$trackingNumber,
				sprintf('poll-%s-%s', $trackingNumber, $update->status),
				$update->status,
				new \DateTimeImmutable(),
			);
			$event->setShipmentId($shipment->getId());
			$this->trackingSyncService->syncEvent($event);
			++$updated;
		}

		return $updated;
	}
}
