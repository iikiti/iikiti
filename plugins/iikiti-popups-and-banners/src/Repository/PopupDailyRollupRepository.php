<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Repository;

use Doctrine\DBAL\Connection;

final readonly class PopupDailyRollupRepository
{
	public function __construct(
		private Connection $connection,
	) {
	}

	/**
	 * Atomically increments a daily counter bucket (`impression`, `dismiss`, `click`, `conversion`).
	 */
	public function increment(
		int $siteId,
		int $campaignId,
		string $metric,
		string $variantKey = 'default',
		?\DateTimeImmutable $date = null,
	): void {
		$column = match ($metric) {
			'impression' => 'impressions',
			'dismiss' => 'dismissals',
			'click' => 'clicks',
			'conversion' => 'conversions',
			default => throw new \InvalidArgumentException(sprintf('Unsupported popup metric "%s".', $metric)),
		};

		$rollupDate = ($date ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
		$variant = '' !== trim($variantKey) ? substr(trim($variantKey), 0, 64) : 'default';

		$sql = sprintf(
			'INSERT INTO popup_daily_rollups (site_id, campaign_id, variant_key, rollup_date, %s, updated_at) '.
			'VALUES (:siteId, :campaignId, :variantKey, :rollupDate, 1, NOW()) '.
			'ON CONFLICT (site_id, campaign_id, variant_key, rollup_date) '.
			'DO UPDATE SET %s = popup_daily_rollups.%s + 1, updated_at = NOW()',
			$column,
			$column,
			$column,
		);

		$this->connection->executeStatement($sql, [
			'siteId' => $siteId,
			'campaignId' => $campaignId,
			'variantKey' => $variant,
			'rollupDate' => $rollupDate,
		]);
	}

	/**
	 * @param list<int> $campaignIds
	 *
	 * @return array<int, array{impressions: int, dismissals: int, clicks: int, conversions: int}>
	 */
	public function summarizeByCampaign(int $siteId, array $campaignIds, int $days = 30): array
	{
		if ([] === $campaignIds) {
			return [];
		}

		$since = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->
			modify(sprintf('-%d days', max(1, min(365, $days))))->
			format('Y-m-d');

		$rows = $this->connection->fetchAllAssociative(
			'SELECT campaign_id, SUM(impressions) AS impressions, SUM(dismissals) AS dismissals, '.
			'SUM(clicks) AS clicks, SUM(conversions) AS conversions '.
			'FROM popup_daily_rollups '.
			'WHERE site_id = :siteId AND campaign_id = ANY(:ids::bigint[]) AND rollup_date >= :since '.
			'GROUP BY campaign_id',
			[
				'siteId' => $siteId,
				'ids' => '{'.implode(',', array_map('intval', $campaignIds)).'}',
				'since' => $since,
			],
		);

		$summary = [];
		foreach ($rows as $row) {
			$summary[(int) $row['campaign_id']] = [
				'impressions' => (int) ($row['impressions'] ?? 0),
				'dismissals' => (int) ($row['dismissals'] ?? 0),
				'clicks' => (int) ($row['clicks'] ?? 0),
				'conversions' => (int) ($row['conversions'] ?? 0),
			];
		}

		return $summary;
	}

	/**
	 * @return list<array{date: string, variantKey: string, impressions: int, dismissals: int, clicks: int, conversions: int}>
	 */
	public function fetchSeries(int $siteId, int $campaignId, int $days = 30): array
	{
		$since = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->
			modify(sprintf('-%d days', max(1, min(365, $days))))->
			format('Y-m-d');

		$rows = $this->connection->fetchAllAssociative(
			'SELECT rollup_date, variant_key, impressions, dismissals, clicks, conversions '.
			'FROM popup_daily_rollups '.
			'WHERE site_id = :siteId AND campaign_id = :campaignId AND rollup_date >= :since '.
			'ORDER BY rollup_date ASC, variant_key ASC',
			[
				'siteId' => $siteId,
				'campaignId' => $campaignId,
				'since' => $since,
			],
		);

		return array_map(static fn (array $row): array => [
			'date' => (string) $row['rollup_date'],
			'variantKey' => (string) $row['variant_key'],
			'impressions' => (int) $row['impressions'],
			'dismissals' => (int) $row['dismissals'],
			'clicks' => (int) $row['clicks'],
			'conversions' => (int) $row['conversions'],
		], $rows);
	}
}
