<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\WebPush\Message\DeliverWebPushBatchMessage;
use iikiti\Extension\WebPush\Message\DispatchWebPushCampaignMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class DispatchWebPushCampaignHandler
{
	public const int BATCH_SIZE = 50;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(DispatchWebPushCampaignMessage $message): void
	{
		$campaignsTable = $this->tableNames->resolve('web_push_campaigns');

		// Atomic campaign claim prevents duplicate fan-out on Messenger redelivery.
		$campaign = $this->connection->fetchAssociative(
			sprintf(
				'UPDATE %s
				 SET status = \'sending\', started_at = COALESCE(started_at, NOW()), updated_at = NOW()
				 WHERE id = :id AND site_id = :siteId AND status IN (\'queued\', \'scheduled\')
				 RETURNING id, site_id, consent_category, target_topic_ids, segment_rules',
				$campaignsTable,
			),
			['id' => $message->campaignId, 'siteId' => $message->siteId],
		);

		if (false === $campaign) {
			return;
		}

		$campaignId = (int) $campaign['id'];
		$siteId = (int) $campaign['site_id'];
		$consentCategory = (string) $campaign['consent_category'];
		$topicIds = $this->decodeIntList($campaign['target_topic_ids']);
		$segmentRules = $this->decodeArray($campaign['segment_rules']);

		$lastId = 0;
		$totalTargeted = 0;

		while (true) {
			$subIds = $this->fetchMatchingSubscriptionBatch($siteId, $consentCategory, $topicIds, $segmentRules, $lastId);
			if ([] === $subIds) {
				break;
			}

			$lastId = $subIds[array_key_last($subIds)];
			$deliveryIds = $this->insertPendingDeliveries($siteId, $campaignId, $subIds);
			$totalTargeted += count($deliveryIds);

			if ([] !== $deliveryIds) {
				$this->messageBus->dispatch(new DeliverWebPushBatchMessage($campaignId, $siteId, $deliveryIds));
			}
		}

		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET fanout_completed_at = NOW(), total_targeted = :total, updated_at = NOW()
				 WHERE id = :id AND site_id = :siteId',
				$campaignsTable,
			),
			['id' => $campaignId, 'siteId' => $siteId, 'total' => $totalTargeted],
		);

		// Handles the 0-recipient case cleanly and avoids premature completion races.
		self::tryCompleteCampaign($this->connection, $this->tableNames, $campaignId);
	}

	/**
	 * Atomically transitions a campaign to 'sent' only after fan-out finished and
	 * zero pending/sending/retrying delivery rows remain.
	 */
	public static function tryCompleteCampaign(
		Connection $connection,
		DatabaseTableNameResolver $tableNames,
		int $campaignId,
	): void {
		$campaignsTable = $tableNames->resolve('web_push_campaigns');
		$deliveriesTable = $tableNames->resolve('web_push_deliveries');

		$connection->executeStatement(
			sprintf(
				'UPDATE %s
				 SET status = \'sent\', completed_at = NOW(), updated_at = NOW()
				 WHERE id = :id
				   AND status = \'sending\'
				   AND fanout_completed_at IS NOT NULL
				   AND NOT EXISTS (
				       SELECT 1 FROM %s d
				       WHERE d.campaign_id = :id AND d.status IN (\'pending\', \'sending\', \'retrying\')
				   )',
				$campaignsTable,
				$deliveriesTable,
			),
			['id' => $campaignId],
		);
	}

	/**
	 * @param list<int>            $topicIds
	 * @param array<string, mixed> $segmentRules
	 *
	 * @return list<int>
	 */
	private function fetchMatchingSubscriptionBatch(
		int $siteId,
		string $consentCategory,
		array $topicIds,
		array $segmentRules,
		int $lastId,
	): array {
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');
		$membershipsTable = $this->tableNames->resolve('user_group_memberships');

		$wheres = [
			's.site_id = :siteId',
			's.status = \'active\'',
			's.id > :lastId',
			// Use jsonb_exists() instead of `?` so DBAL does not treat `?` as a positional parameter.
			'jsonb_exists(s.consent_categories, :consentCategory)',
		];
		$params = [
			'siteId' => $siteId,
			'lastId' => $lastId,
			'consentCategory' => $consentCategory,
		];
		$types = [];

		if ([] !== $topicIds) {
			$wheres[] = sprintf(
				'EXISTS (SELECT 1 FROM %s st WHERE st.subscription_id = s.id AND st.topic_id IN (:topicIds))',
				$subTopicsTable,
			);
			$params['topicIds'] = $topicIds;
			$types['topicIds'] = ArrayParameterType::INTEGER;
		}

		$locales = $this->decodeStringList($segmentRules['locales'] ?? $segmentRules['locale'] ?? null);
		if ([] !== $locales) {
			$wheres[] = 's.locale IN (:locales)';
			$params['locales'] = $locales;
			$types['locales'] = ArrayParameterType::STRING;
		}

		$authState = $segmentRules['auth_state'] ?? null;
		if ('authenticated' === $authState) {
			$wheres[] = 's.user_id IS NOT NULL';
		} elseif ('anonymous' === $authState) {
			$wheres[] = 's.user_id IS NULL';
		}

		$userIds = $this->decodeIntList($segmentRules['user_ids'] ?? null);
		if ([] !== $userIds) {
			$wheres[] = 's.user_id IN (:userIds)';
			$params['userIds'] = $userIds;
			$types['userIds'] = ArrayParameterType::INTEGER;
		}

		$groupIds = $this->decodeIntList($segmentRules['user_group_ids'] ?? null);
		if ([] !== $groupIds) {
			$wheres[] = sprintf(
				'EXISTS (SELECT 1 FROM %s m WHERE m.user_id = s.user_id AND m.group_id IN (:groupIds))',
				$membershipsTable,
			);
			$params['groupIds'] = $groupIds;
			$types['groupIds'] = ArrayParameterType::INTEGER;
		}

		$tags = $this->decodeStringList($segmentRules['tags'] ?? null);
		if ([] !== $tags) {
			// Use jsonb_exists_any() instead of `?|` so DBAL does not parse `?` as a placeholder.
			$wheres[] = 'jsonb_exists_any(s.tags, ARRAY[:tags]::text[])';
			$params['tags'] = $tags;
			$types['tags'] = ArrayParameterType::STRING;
		}

		$sql = sprintf(
			'SELECT s.id FROM %s s WHERE %s ORDER BY s.id ASC LIMIT %d',
			$subsTable,
			implode(' AND ', $wheres),
			self::BATCH_SIZE,
		);

		$rows = $this->connection->fetchFirstColumn($sql, $params, $types);

		return array_map('intval', $rows);
	}

	/**
	 * Set-based idempotent insert for up to BATCH_SIZE delivery rows (single DB round-trip).
	 *
	 * @param list<int> $subscriptionIds
	 *
	 * @return list<int>
	 */
	private function insertPendingDeliveries(int $siteId, int $campaignId, array $subscriptionIds): array
	{
		if ([] === $subscriptionIds) {
			return [];
		}

		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');
		$ids = $this->connection->fetchFirstColumn(
			sprintf(
				'INSERT INTO %s (site_id, campaign_id, subscription_id, status, created_at)
				 SELECT :siteId, :campaignId, s_id, \'pending\', NOW()
				 FROM unnest(ARRAY[:subIds]::bigint[]) AS s_id
				 ON CONFLICT (campaign_id, subscription_id) DO NOTHING
				 RETURNING id',
				$deliveriesTable,
			),
			[
				'siteId' => $siteId,
				'campaignId' => $campaignId,
				'subIds' => $subscriptionIds,
			],
			['subIds' => ArrayParameterType::INTEGER],
		);

		return array_map('intval', $ids);
	}

	/** @return array<string, mixed> */
	private function decodeArray(mixed $value): array
	{
		if (is_array($value)) {
			/** @var array<string, mixed> $value */
			return $value;
		}
		if (is_string($value) && '' !== $value) {
			$decoded = json_decode($value, true);

			return is_array($decoded) ? $decoded : [];
		}

		return [];
	}

	/** @return list<int> */
	private function decodeIntList(mixed $value): array
	{
		if (is_string($value)) {
			$decoded = json_decode($value, true);
			$raw = is_array($decoded) ? $decoded : [];
		} elseif (is_array($value)) {
			$raw = $value;
		} else {
			$raw = [];
		}
		$result = [];
		foreach ($raw as $item) {
			if (is_int($item) && $item > 0) {
				$result[] = $item;
			} elseif (is_string($item) && ctype_digit($item) && (int) $item > 0) {
				$result[] = (int) $item;
			}
		}

		return array_values(array_unique($result));
	}

	/** @return list<string> */
	private function decodeStringList(mixed $value): array
	{
		if (is_string($value) && '' !== trim($value)) {
			return [trim($value)];
		}
		if (!is_array($value)) {
			return [];
		}
		$result = [];
		foreach ($value as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$result[] = trim($item);
			}
		}

		return array_values(array_unique($result));
	}
}
