<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryRepository;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;

/**
 * Replays dead-letter or historical webhook deliveries as fresh deliveries with
 * new `delivery_uuid` values so receivers' replay-window checks accept them.
 */
final readonly class WebhookReplayService
{
	public const MAX_BULK_REPLAY = 100;

	public function __construct(
		private WebhookDeliveryRepository $deliveries,
		private WebhookSubscriptionRepository $subscriptions,
		private WebhookDispatcher $dispatcher,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public function replay(int $siteId, int $deliveryId): int
	{
		$source = $this->deliveries->findOneBySiteAndId($siteId, $deliveryId);
		if (!$source instanceof WebhookDelivery) {
			throw new \InvalidArgumentException(sprintf('Webhook delivery #%d not found.', $deliveryId));
		}

		$subscription = $this->subscriptions->findOneBySiteAndId($siteId, $source->getSubscriptionId());
		if (!$subscription instanceof WebhookSubscription) {
			throw new \InvalidArgumentException('Parent webhook subscription no longer exists.');
		}

		$newId = $this->dispatcher->enqueueDelivery(
			siteId: $siteId,
			subscriptionId: $subscription->getId() ?? 0,
			eventType: $source->getEventType(),
			data: [],
			maxAttempts: 1 + $subscription->getMaxRetries(),
			idempotencyKey: null,
			isTest: $source->isTest(),
			replayedFromDeliveryId: $source->getId(),
			preBuiltPayloadJson: $source->getPayloadJson(),
		);
		if (null === $newId) {
			throw new \RuntimeException('Failed to enqueue replayed webhook delivery.');
		}

		$this->auditRecorder?->record(
			summary: sprintf('Replayed webhook delivery #%d as #%d', $deliveryId, $newId),
			action: 'webhook_delivery_replayed',
			objectType: 'webhook_delivery',
			objectId: $newId,
			details: ['sourceDeliveryId' => $deliveryId, 'subscriptionId' => $subscription->getId()],
		);

		return $newId;
	}

	/**
	 * @param list<int> $deliveryIds
	 *
	 * @return array{replayedIds: list<int>, failedIds: list<int>}
	 */
	public function replayBulk(int $siteId, array $deliveryIds): array
	{
		$unique = array_slice(array_values(array_unique(array_map('intval', $deliveryIds))), 0, self::MAX_BULK_REPLAY);
		$replayed = [];
		$failed = [];

		foreach ($unique as $id) {
			try {
				$replayed[] = $this->replay($siteId, $id);
			} catch (\Throwable) {
				$failed[] = $id;
			}
		}

		return [
			'replayedIds' => $replayed,
			'failedIds' => $failed,
		];
	}
}
