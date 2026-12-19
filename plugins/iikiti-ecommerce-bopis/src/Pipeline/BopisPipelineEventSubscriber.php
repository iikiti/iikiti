<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pipeline;

use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceBopis\Event\PickupCompletedEvent;
use iikiti\Extension\EcommerceBopis\Event\PickupExpiredEvent;
use iikiti\Extension\EcommerceBopis\Event\PickupReadyEvent;
use iikiti\Extension\EcommerceBopis\Event\PosOrderCompletedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class BopisPipelineEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private AsyncPipelineDispatcher $pipelineDispatcher,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			PickupReadyEvent::class => 'onPickupReady',
			PickupCompletedEvent::class => 'onPickupCompleted',
			PickupExpiredEvent::class => 'onPickupExpired',
			PosOrderCompletedEvent::class => 'onPosOrderCompleted',
		];
	}

	public function onPickupReady(PickupReadyEvent $event): void
	{
		$this->pipelineDispatcher->dispatch(
			siteId: $event->siteId,
			triggerKey: BopisPipelineTriggerProvider::TRIGGER_PICKUP_READY,
			triggerPayload: [
				'site_id' => $event->siteId,
				'pickup_order_id' => $event->pickupOrderId,
				'order_id' => $event->orderId,
				'order_number' => $event->orderNumber,
				'business_location_id' => $event->businessLocationId,
				'expires_at' => $event->expiresAt,
			],
		);
	}

	public function onPickupCompleted(PickupCompletedEvent $event): void
	{
		$this->pipelineDispatcher->dispatch(
			siteId: $event->siteId,
			triggerKey: BopisPipelineTriggerProvider::TRIGGER_PICKUP_COMPLETED,
			triggerPayload: [
				'site_id' => $event->siteId,
				'pickup_order_id' => $event->pickupOrderId,
				'order_id' => $event->orderId,
				'order_number' => $event->orderNumber,
				'business_location_id' => $event->businessLocationId,
			],
		);
	}

	public function onPickupExpired(PickupExpiredEvent $event): void
	{
		$this->pipelineDispatcher->dispatch(
			siteId: $event->siteId,
			triggerKey: BopisPipelineTriggerProvider::TRIGGER_PICKUP_EXPIRED,
			triggerPayload: [
				'site_id' => $event->siteId,
				'pickup_order_id' => $event->pickupOrderId,
				'order_id' => $event->orderId,
				'order_number' => $event->orderNumber,
				'business_location_id' => $event->businessLocationId,
			],
		);
	}

	public function onPosOrderCompleted(PosOrderCompletedEvent $event): void
	{
		$this->pipelineDispatcher->dispatch(
			siteId: $event->siteId,
			triggerKey: BopisPipelineTriggerProvider::TRIGGER_POS_ORDER_COMPLETED,
			triggerPayload: [
				'site_id' => $event->siteId,
				'order_id' => $event->orderId,
				'order_number' => $event->orderNumber,
				'business_location_id' => $event->businessLocationId,
				'pos_session_id' => $event->posSessionId,
				'tender_type' => $event->tenderType,
				'amount_minor' => $event->amountMinor,
				'currency_code' => $event->currencyCode,
			],
		);
	}
}
