<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\RelatedContent\Cache\CoPurchasePairGenerationMarker;

/**
 * Computes privacy-safe frequently-bought-together product pairs from paid orders.
 *
 * Enforces a hard minimum distinct-customer k-threshold (`max(3, $minCustomers)`)
 * using `COALESCE(o.user_id::text, encode(sha256(convert_to(NULLIF(trim(lower(o.customer_email)), ''), 'UTF8')), 'hex'))`
 * computed purely in SQL and never stored. Rows without a customer identifier are skipped.
 */
final readonly class CoPurchaseRollupBuilder
{
	public const int MIN_CUSTOMERS_FLOOR = 3;
	public const int DEFAULT_LOOKBACK_DAYS = 180;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private DatabaseCacheManager $cacheManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @return int Number of pair rows written
	 */
	public function rebuildForSite(
		int $siteId,
		int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS,
		int $minCustomers = self::MIN_CUSTOMERS_FLOOR,
	): int {
		if ($siteId <= 0) {
			return 0;
		}
		$boundedDays = max(30, min(730, $lookbackDays));
		$boundedMinCustomers = max(self::MIN_CUSTOMERS_FLOOR, $minCustomers);
		$since = new \DateTimeImmutable(sprintf('-%d days', $boundedDays), new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$pairsTable = $this->tableNames->resolve('ecommerce_copurchase_pairs');
		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		$itemsTable = $this->tableNames->resolve('ecommerce_order_items');
		$variantsTable = $this->tableNames->resolve('ecommerce_product_variants');

		$insertedCount = 0;
		$this->connection->transactional(function () use (
			$pairsTable,
			$ordersTable,
			$itemsTable,
			$variantsTable,
			$siteId,
			$since,
			$boundedMinCustomers,
			&$insertedCount,
		): void {
			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE site_id = :site_id', $pairsTable),
				['site_id' => $siteId],
			);

			$insertedCount = (int) $this->connection->executeStatement(
				sprintf(
					"WITH raw_order_products AS (".
					"SELECT DISTINCT o.id AS order_id, ".
					"COALESCE(o.user_id::text, encode(sha256(convert_to(NULLIF(trim(lower(o.customer_email)), ''), 'UTF8')), 'hex')) AS customer_key, ".
					"v.product_id ".
					"FROM %s o ".
					"INNER JOIN %s oi ON oi.order_id = o.id ".
					"INNER JOIN %s v ON v.id = oi.variant_id ".
					"WHERE o.site_id = :site_id ".
					"AND o.state IN ('paid', 'processing', 'partially_shipped', 'shipped', 'completed') ".
					"AND o.created_at >= :since".
					"), eligible_order_products AS (".
					"SELECT order_id, customer_key, product_id FROM raw_order_products WHERE customer_key IS NOT NULL".
					"), product_counts AS (".
					"SELECT product_id, COUNT(DISTINCT order_id)::double precision AS prod_orders ".
					"FROM eligible_order_products GROUP BY product_id".
					"), total_orders AS (".
					"SELECT GREATEST(COUNT(DISTINCT order_id), 1)::double precision AS cnt FROM eligible_order_products".
					"), pair_stats AS (".
					"SELECT a.product_id, b.product_id AS related_product_id, ".
					"COUNT(DISTINCT a.customer_key) AS customer_count, ".
					"COUNT(DISTINCT a.order_id) AS order_count ".
					"FROM eligible_order_products a ".
					"INNER JOIN eligible_order_products b ON b.order_id = a.order_id AND b.product_id <> a.product_id ".
					"GROUP BY a.product_id, b.product_id ".
					"HAVING COUNT(DISTINCT a.customer_key) >= :min_customers".
					") ".
					"INSERT INTO %s (site_id, product_id, related_product_id, customer_count, order_count, lift, score, computed_at) ".
					"SELECT :site_id, ps.product_id, ps.related_product_id, ps.customer_count, ps.order_count, ".
					"(ps.order_count::double precision * t.cnt) / GREATEST(pa.prod_orders * pb.prod_orders, 1.0) AS lift, ".
					"ps.customer_count::double precision * ((ps.order_count::double precision * t.cnt) / GREATEST(pa.prod_orders * pb.prod_orders, 1.0)) AS score, ".
					"NOW() ".
					"FROM pair_stats ps ".
					"INNER JOIN product_counts pa ON pa.product_id = ps.product_id ".
					"INNER JOIN product_counts pb ON pb.product_id = ps.related_product_id ".
					"CROSS JOIN total_orders t",
					$ordersTable,
					$itemsTable,
					$variantsTable,
					$pairsTable,
				),
				[
					'site_id' => $siteId,
					'since' => $since,
					'min_customers' => $boundedMinCustomers,
				],
			);
		});

		$this->cacheManager->bumpGeneration(CoPurchasePairGenerationMarker::class);
		$this->auditRecorder->record(
			summary: sprintf('Rebuilt co-purchase pairs for site #%d (%d pairs, minCustomers=%d, lookbackDays=%d)', $siteId, $insertedCount, $boundedMinCustomers, $boundedDays),
			action: 'ecommerce_copurchase_rebuilt',
			objectType: 'ecommerce_copurchase_pairs',
			details: ['pairCount' => $insertedCount, 'minCustomers' => $boundedMinCustomers, 'lookbackDays' => $boundedDays],
			siteId: $siteId,
			actorType: 'system',
		);

		return $insertedCount;
	}
}
