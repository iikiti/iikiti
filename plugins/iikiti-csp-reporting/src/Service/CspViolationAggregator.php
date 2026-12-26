<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Aggregates normalized CSP violation reports per site, blocked origin, and
 * effective directive using a single indexed GROUP BY query (no N+1s).
 */
final readonly class CspViolationAggregator
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * @return list<array{
	 *     blockedOrigin: string,
	 *     effectiveDirective: string,
	 *     hitCount: int,
	 *     uniqueIps: int,
	 *     firstSeenAt: string,
	 *     lastSeenAt: string,
	 *     samplePaths: list<string>
	 * }>
	 */
	public function aggregateOriginsForSite(
		int $siteId,
		int $windowDays = 7,
		int $minHits = 1,
		int $limit = 100,
	): array {
		$windowDays = max(1, min(365, $windowDays));
		$minHits = max(1, $minHits);
		$limit = max(1, min(500, $limit));
		$since = new \DateTimeImmutable()->modify(sprintf('-%d days', $windowDays));
		$table = $this->tableNames->resolve('csp_reports');

		$sql = sprintf(<<<'SQL'
			SELECT
				blocked_origin,
				COALESCE(effective_directive, violated_directive, 'unknown') AS directive,
				COUNT(*) AS hit_count,
				COUNT(DISTINCT client_ip) AS unique_ips,
				MIN(created_at) AS first_seen_at,
				MAX(created_at) AS last_seen_at,
				(ARRAY_TO_JSON((ARRAY_AGG(DISTINCT document_path) FILTER (WHERE document_path IS NOT NULL AND document_path <> ''))[1:10]))::text AS sample_paths_json
			FROM %s
			WHERE site_id = :site_id
				AND created_at >= :since
				AND blocked_origin IS NOT NULL
				AND blocked_origin <> ''
			GROUP BY blocked_origin, COALESCE(effective_directive, violated_directive, 'unknown')
			HAVING COUNT(*) >= :min_hits
			ORDER BY hit_count DESC, last_seen_at DESC
			LIMIT :limit
			SQL, $table);

		$rows = $this->connection->fetchAllAssociative(
			$sql,
			[
				'site_id' => $siteId,
				'since' => $since->format('Y-m-d H:i:s'),
				'min_hits' => $minHits,
				'limit' => $limit,
			],
			[
				'site_id' => ParameterType::INTEGER,
				'min_hits' => ParameterType::INTEGER,
				'limit' => ParameterType::INTEGER,
			],
		);

		$results = [];
		foreach ($rows as $row) {
			$rawPaths = $row['sample_paths_json'] ?? null;
			$samplePaths = [];
			if (is_string($rawPaths) && '' !== $rawPaths) {
				$decoded = json_decode($rawPaths, true);
				if (is_array($decoded)) {
					foreach ($decoded as $p) {
						if (is_string($p) && '' !== $p) {
							$samplePaths[] = $p;
						}
					}
				}
			}

			$results[] = [
				'blockedOrigin' => (string) ($row['blocked_origin'] ?? ''),
				'effectiveDirective' => (string) ($row['directive'] ?? 'unknown'),
				'hitCount' => (int) ($row['hit_count'] ?? 0),
				'uniqueIps' => (int) ($row['unique_ips'] ?? 0),
				'firstSeenAt' => (string) ($row['first_seen_at'] ?? ''),
				'lastSeenAt' => (string) ($row['last_seen_at'] ?? ''),
				'samplePaths' => $samplePaths,
			];
		}

		return $results;
	}

	/**
	 * @return array{windowDays: int, totalReports: int, uniqueOrigins: int, topDirectives: list<array{directive: string, count: int}>}
	 */
	public function getSummaryForSite(int $siteId, int $windowDays = 7): array
	{
		$windowDays = max(1, min(365, $windowDays));
		$since = new \DateTimeImmutable()->modify(sprintf('-%d days', $windowDays));
		$table = $this->tableNames->resolve('csp_reports');

		$totals = $this->connection->fetchAssociative(
			sprintf(<<<'SQL'
				SELECT
					COUNT(*) AS total_reports,
					COUNT(DISTINCT blocked_origin) AS unique_origins
				FROM %s
				WHERE site_id = :site_id
					AND created_at >= :since
				SQL, $table),
			[
				'site_id' => $siteId,
				'since' => $since->format('Y-m-d H:i:s'),
			],
			[
				'site_id' => ParameterType::INTEGER,
			],
		);

		$directives = $this->connection->fetchAllAssociative(
			sprintf(<<<'SQL'
				SELECT
					COALESCE(effective_directive, violated_directive, 'unknown') AS directive,
					COUNT(*) AS hit_count
				FROM %s
				WHERE site_id = :site_id
					AND created_at >= :since
				GROUP BY COALESCE(effective_directive, violated_directive, 'unknown')
				ORDER BY hit_count DESC
				LIMIT 10
				SQL, $table),
			[
				'site_id' => $siteId,
				'since' => $since->format('Y-m-d H:i:s'),
			],
			[
				'site_id' => ParameterType::INTEGER,
			],
		);

		$topDirectives = [];
		foreach ($directives as $row) {
			$topDirectives[] = [
				'directive' => (string) ($row['directive'] ?? 'unknown'),
				'count' => (int) ($row['hit_count'] ?? 0),
			];
		}

		return [
			'windowDays' => $windowDays,
			'totalReports' => (int) ($totals['total_reports'] ?? 0),
			'uniqueOrigins' => (int) ($totals['unique_origins'] ?? 0),
			'topDirectives' => $topDirectives,
		];
	}
}
