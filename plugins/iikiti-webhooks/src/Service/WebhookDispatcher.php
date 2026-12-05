<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Message\DeliverWebhook;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Enqueues matching site-scoped webhook deliveries via DBAL (never calling
 * EntityManager::flush()) and dispatches asynchronous DeliverWebhook messages.
 */
final readonly class WebhookDispatcher
{
	public const API_VERSION = '2026-12-01';
	public const MAX_PAYLOAD_BYTES = 262144; // 256 KiB

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private WebhookEventCatalog $catalog,
		private MessageBusInterface $messageBus,
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * Dispatches a domain event to all matching enabled subscriptions for the site.
	 *
	 * @param array<string,mixed>  $data
	 * @param array<string,string> $filterAttributes
	 * @param list<int>            $excludeSubscriptionIds
	 *
	 * @return list<int> Created delivery IDs
	 */
	public function dispatchEvent(
		int $siteId,
		string $eventType,
		array $data,
		?string $idempotencyKey = null,
		array $filterAttributes = [],
		?int $targetSubscriptionId = null,
		array $excludeSubscriptionIds = [],
	): array {
		if ($siteId <= 0) {
			return [];
		}

		$subsTable = $this->tableNames->resolve('webhook_subscriptions');
		$params = ['siteId' => $siteId];
		$extraWhere = '';
		if (null !== $targetSubscriptionId && $targetSubscriptionId > 0) {
			$extraWhere = ' AND id = :targetSubId';
			$params['targetSubId'] = $targetSubscriptionId;
		}
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, event_types, event_filters, max_retries
				 FROM %s
				 WHERE site_id = :siteId
				   AND enabled = TRUE
				   AND (circuit_open_until IS NULL OR circuit_open_until <= NOW())%s
				 ORDER BY id ASC',
				$subsTable,
				$extraWhere,
			),
			$params,
		);

		if ([] === $rows) {
			return [];
		}

		$excludedSet = array_flip($excludeSubscriptionIds);
		$deliveryIds = [];
		foreach ($rows as $row) {
			$subscriptionId = (int) $row['id'];
			if (null === $targetSubscriptionId && isset($excludedSet[$subscriptionId])) {
				continue;
			}
			$patterns = $this->decodeEventTypes($row['event_types'] ?? '[]');
			if (null === $targetSubscriptionId && !$this->catalog->matches($patterns, $eventType)) {
				continue;
			}
			if (null === $targetSubscriptionId && !$this->matchesEventFilters($this->decodeEventFilters($row['event_filters'] ?? '{}'), $filterAttributes)) {
				continue;
			}
			$maxAttempts = max(1, min(11, 1 + (int) ($row['max_retries'] ?? 5)));
			$deliveryId = $this->enqueueDelivery(
				siteId: $siteId,
				subscriptionId: $subscriptionId,
				eventType: $eventType,
				data: $data,
				maxAttempts: $maxAttempts,
				idempotencyKey: $idempotencyKey,
				isTest: false,
				replayedFromDeliveryId: null,
			);
			if (null !== $deliveryId) {
				$deliveryIds[] = $deliveryId;
			}
		}

		return $deliveryIds;
	}

	/**
	 * Persists a single delivery via DBAL and dispatches DeliverWebhook.
	 *
	 * @param array<string,mixed> $data
	 */
	public function enqueueDelivery(
		int $siteId,
		int $subscriptionId,
		string $eventType,
		array $data,
		int $maxAttempts = 6,
		?string $idempotencyKey = null,
		bool $isTest = false,
		?int $replayedFromDeliveryId = null,
		?string $preBuiltPayloadJson = null,
	): ?int {
		$deliveryUuid = 'msg_'.Uuid::v7()->toRfc4122();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		if (null !== $preBuiltPayloadJson) {
			$payloadJson = $preBuiltPayloadJson;
		} else {
			$envelope = [
				'id' => $deliveryUuid,
				'event' => $eventType,
				'api_version' => self::API_VERSION,
				'timestamp' => $now->format(\DateTimeInterface::ATOM),
				'site_id' => $siteId,
				'data' => $data,
			];
			try {
				$payloadJson = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			} catch (\JsonException $exception) {
				$this->logger?->warning('Failed to JSON-encode webhook payload.', [
					'eventType' => $eventType,
					'siteId' => $siteId,
					'error' => $exception->getMessage(),
				]);

				return null;
			}
		}

		if (strlen($payloadJson) > self::MAX_PAYLOAD_BYTES) {
			$this->logger?->warning('Webhook payload exceeded 256 KiB cap and was skipped.', [
				'eventType' => $eventType,
				'siteId' => $siteId,
				'bytes' => strlen($payloadJson),
			]);

			return null;
		}

		$deliveriesTable = $this->tableNames->resolve('webhook_deliveries');
		$insertedId = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (
					site_id, subscription_id, delivery_uuid, event_type, idempotency_key,
					payload_json, status, attempt_count, max_attempts, is_test,
					replayed_from_delivery_id, created_at
				) VALUES (
					:siteId, :subscriptionId, :deliveryUuid, :eventType, :idempotencyKey,
					:payloadJson, :status, 0, :maxAttempts, :isTest,
					:replayedFromDeliveryId, :createdAt
				) RETURNING id',
				$deliveriesTable,
			),
			[
				'siteId' => $siteId,
				'subscriptionId' => $subscriptionId,
				'deliveryUuid' => $deliveryUuid,
				'eventType' => $eventType,
				'idempotencyKey' => null !== $idempotencyKey ? mb_substr($idempotencyKey, 0, 128) : null,
				'payloadJson' => $payloadJson,
				'status' => WebhookDelivery::STATUS_PENDING,
				'maxAttempts' => max(1, min(11, $maxAttempts)),
				'isTest' => $isTest ? 'true' : 'false',
				'replayedFromDeliveryId' => $replayedFromDeliveryId,
				'createdAt' => $now->format('Y-m-d H:i:sP'),
			],
		);

		$deliveryId = is_numeric($insertedId) ? (int) $insertedId : null;
		if (null !== $deliveryId) {
			$this->messageBus->dispatch(new DeliverWebhook($deliveryId));
		}

		return $deliveryId;
	}

	/**
	 * @return list<string>
	 */
	private function decodeEventTypes(mixed $raw): array
	{
		if (is_array($raw)) {
			return array_values(array_filter($raw, 'is_string'));
		}
		if (!is_string($raw) || '' === $raw) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeEventFilters(mixed $raw): array
	{
		if (is_array($raw)) {
			return $raw;
		}
		if (!is_string($raw) || '' === $raw) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param array<string,mixed>  $filters
	 * @param array<string,string> $attributes
	 */
	private function matchesEventFilters(array $filters, array $attributes): bool
	{
		foreach ($filters as $key => $allowed) {
			if ('' === $key) {
				continue;
			}
			$allowedList = is_array($allowed) ?
				array_values(array_filter($allowed, static fn (mixed $v): bool => is_string($v) && '' !== trim($v))) :
				(is_string($allowed) && '' !== trim($allowed) ? [trim($allowed)] : []);
			if ([] === $allowedList) {
				continue;
			}
			$actual = $attributes[$key] ?? null;
			if (null === $actual || !in_array($actual, $allowedList, true)) {
				return false;
			}
		}

		return true;
	}
}
