<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceShipping\Entity\Shipment;
use iikiti\Extension\EcommerceShippingCarriers\Entity\ShippingTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Pipeline\ShippingCarriersPipelineProvider;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

final readonly class TrackingSyncService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
		#[Target('ecommerce_shipment')]
		private ?WorkflowInterface $shipmentWorkflow = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function syncEvent(ShippingTrackingEvent $event): void
	{
		$shipment = $this->entityManager->getRepository(Shipment::class)->findOneBy([
			'siteId' => $event->getSiteId(),
			'trackingNumber' => $event->getTrackingNumber(),
		]);
		if (!$shipment instanceof Shipment) {
			return;
		}
		if (null === $event->getShipmentId()) {
			$event->setShipmentId($shipment->getId());
		}

		$status = strtolower($event->getStatus());
		$transitioned = false;
		if (null !== $this->shipmentWorkflow) {
			if (in_array($status, ['in_transit', 'out_for_delivery'], true)) {
				if ($this->shipmentWorkflow->can($shipment, 'ship')) {
					$this->shipmentWorkflow->apply($shipment, 'ship');
					$transitioned = true;
				}
				if ($this->shipmentWorkflow->can($shipment, 'mark_in_transit')) {
					$this->shipmentWorkflow->apply($shipment, 'mark_in_transit');
					$transitioned = true;
				}
			} elseif ('delivered' === $status) {
				if ($this->shipmentWorkflow->can($shipment, 'ship')) {
					$this->shipmentWorkflow->apply($shipment, 'ship');
				}
				if ($this->shipmentWorkflow->can($shipment, 'deliver')) {
					$this->shipmentWorkflow->apply($shipment, 'deliver');
					$transitioned = true;
				}
			} elseif ('return_to_sender' === $status) {
				if ($this->shipmentWorkflow->can($shipment, 'mark_returned')) {
					$this->shipmentWorkflow->apply($shipment, 'mark_returned');
					$transitioned = true;
				}
			}
		}

		$this->entityManager->flush();

		if ($transitioned) {
			$this->auditRecorder->record(
				summary: sprintf('Updated shipment #%d state to %s from %s tracking', $shipment->getId(), $shipment->getState(), $event->getCarrierCode()),
				action: 'shipping_tracking_updated',
				objectType: 'ecommerce_shipments',
				objectId: $shipment->getId(),
				actorType: 'system',
				siteId: $event->getSiteId(),
			);

			$payload = [
				'site_id' => $event->getSiteId(),
				'shipment_id' => (int) $shipment->getId(),
				'order_id' => $shipment->getOrderId(),
				'carrier_code' => $event->getCarrierCode(),
				'status' => $status,
			];
			$this->pipelineDispatcher?->dispatch($event->getSiteId(), ShippingCarriersPipelineProvider::TRIGGER_TRACKING_UPDATED, $payload);
			if ('delivered' === $status) {
				$this->pipelineDispatcher?->dispatch($event->getSiteId(), ShippingCarriersPipelineProvider::TRIGGER_DELIVERED, $payload);
			}
		}
		if ('exception' === $status) {
			$this->pipelineDispatcher?->dispatch($event->getSiteId(), ShippingCarriersPipelineProvider::TRIGGER_EXCEPTION, [
				'site_id' => $event->getSiteId(),
				'shipment_id' => (int) $shipment->getId(),
				'order_id' => $shipment->getOrderId(),
				'carrier_code' => $event->getCarrierCode(),
				'status' => $status,
			]);
		}
	}
}
