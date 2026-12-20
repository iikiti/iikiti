<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceShipping\Entity\Shipment;
use iikiti\Extension\EcommerceShippingCarriers\EcommerceShippingCarriersBundle;
use iikiti\Extension\EcommerceShippingCarriers\Entity\CarrierConfig;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierAdapterRegistry;
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierCredentialResolver;
use iikiti\Extension\EcommerceShippingCarriers\Service\TrackingSyncService;

final readonly class RefreshTrackingActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private CarrierAdapterRegistry $adapterRegistry,
		private CarrierCredentialResolver $credentialResolver,
		private TrackingSyncService $trackingSyncService,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		$shipmentId = isset($context->inputs['shipment_id']) ? (int) $context->inputs['shipment_id'] : 0;
		$site = $this->credentialResolver->loadSite($siteId);
		if (null === $site || $shipmentId <= 0) {
			return PipelineNodeResult::stopSilently(['reason' => 'invalid_site_or_shipment_id']);
		}
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(EcommerceShippingCarriersBundle::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::stopSilently(['reason' => 'plugin_inactive']);
		}

		$shipment = $this->entityManager->getRepository(Shipment::class)->findOneBy(['id' => $shipmentId, 'siteId' => $siteId]);
		if (!$shipment instanceof Shipment || null === $shipment->getCarrierCode() || null === $shipment->getTrackingNumber()) {
			return PipelineNodeResult::stopSilently(['reason' => 'shipment_not_trackable']);
		}
		$adapter = $this->adapterRegistry->get($shipment->getCarrierCode(), $site);
		$config = $this->entityManager->getRepository(CarrierConfig::class)->findOneBy(['siteId' => $siteId, 'carrierCode' => $shipment->getCarrierCode()]);
		if (null === $adapter || !$config instanceof CarrierConfig) {
			return PipelineNodeResult::stopSilently(['reason' => 'carrier_inactive']);
		}

		$credentials = $this->credentialResolver->resolve($siteId, $adapter->getCarrierCode(), $config->getEnvironment());
		$update = $adapter->fetchTracking($siteId, $shipment->getTrackingNumber(), $credentials);
		if (null === $update) {
			return PipelineNodeResult::continue(['shipment_id' => $shipmentId, 'requested' => false]);
		}

		$event = new ShippingTrackingEvent(
			$siteId,
			$adapter->getCarrierCode(),
			$shipment->getTrackingNumber(),
			sprintf('poll-%s-%s', $shipment->getTrackingNumber(), $update->status),
			$update->status,
			new \DateTimeImmutable(),
		);
		$event->setShipmentId($shipmentId);
		$this->trackingSyncService->syncEvent($event);

		return PipelineNodeResult::continue(['shipment_id' => $shipmentId, 'requested' => true]);
	}
}
