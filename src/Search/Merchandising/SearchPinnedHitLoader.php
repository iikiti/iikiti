<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Merchandising;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Loads pinned search hits in a single batched SQL query against `search_<slug>`
 * using {@see PostgreSQLSearchSqlHelper::buildSecurityAndFilterClause()} so pins
 * enforce identical tenant isolation, DAM visibility/expiry, `allowedTypes`,
 * section/intranet ACLs, and active public filters as organic results.
 */
final class SearchPinnedHitLoader
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
	) {
	}

	/**
	 * @param list<array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int}> $pins
	 *
	 * @return array{
	 *     eligible: list<array{position: int, objectType: string, objectId: int, ruleId: int, rulePriority: int, hit: SearchHit}>,
	 *     skipped: list<array{position: int, objectType: string, objectId: int, ruleId: int, reason: string}>
	 * }
	 */
	public function load(SearchIndex $index, SearchParams $params, array $pins): array
	{
		if ([] === $pins) {
			return ['eligible' => [], 'skipped' => []];
		}

		$connection = $this->entityManager->getConnection();
		$tableName = $this->sqlHelper->getIndexTableName($index, $this->schema);

		$pinParams = $params->withMerchandising(null, []);
		$boundParams = [];
		$pairClauses = [];
		foreach ($pins as $i => $pin) {
			$tk = 'pin_t_'.$i;
			$ik = 'pin_id_'.$i;
			$pairClauses[] = sprintf('(lower(indexed.object_type) = :%s AND indexed.object_id = :%s)', $tk, $ik);
			$boundParams[$tk] = strtolower(trim($pin['objectType']));
			$boundParams[$ik] = $pin['objectId'];
		}

		$securityAndFilter = $this->sqlHelper->buildSecurityAndFilterClause(
			$pinParams,
			'indexed',
			$this->schema,
			$boundParams,
		);

		$sql = sprintf(
			'SELECT indexed.object_type, indexed.object_id, indexed.data '.
			'FROM %s indexed WHERE (%s)%s',
			$tableName,
			implode(' OR ', $pairClauses),
			$securityAndFilter,
		);

		try {
			$rows = $this->executeInSavepoint(
				$connection,
				fn ($conn): array => $conn->executeQuery(
					$sql,
					$boundParams,
					$this->sqlHelper->resolveParameterTypes($boundParams),
				)->fetchAllAssociative(),
			);
		} catch (TableNotFoundException) {
			$skipped = [];
			foreach ($pins as $pin) {
				$skipped[] = [
					'position' => $pin['position'],
					'objectType' => $pin['objectType'],
					'objectId' => $pin['objectId'],
					'ruleId' => $pin['ruleId'],
					'reason' => 'index_table_missing',
				];
			}

			return ['eligible' => [], 'skipped' => $skipped];
		}

		$byKey = [];
		foreach ($rows as $row) {
			$key = strtolower((string) $row['object_type']).':'.(int) $row['object_id'];
			$byKey[$key] = $row;
		}

		$eligible = [];
		$skipped = [];
		foreach ($pins as $pin) {
			$key = strtolower($pin['objectType']).':'.$pin['objectId'];
			if (!isset($byKey[$key])) {
				$skipped[] = [
					'position' => $pin['position'],
					'objectType' => $pin['objectType'],
					'objectId' => $pin['objectId'],
					'ruleId' => $pin['ruleId'],
					'reason' => 'not_indexed_or_ineligible',
				];
				continue;
			}

			$row = $byKey[$key];
			$data = $this->sqlHelper->parseJsonb($row['data'] ?? null);
			$data['_merchandising'] = [
				'pinned' => true,
				'ruleId' => $pin['ruleId'],
				'position' => $pin['position'],
			];

			$eligible[] = [
				...$pin,
				'hit' => new SearchHit(
					id: $row['object_id'],
					type: (string) $row['object_type'],
					rank: 0.0,
					data: $data,
					highlights: [],
				),
			];
		}

		return ['eligible' => $eligible, 'skipped' => $skipped];
	}

	/**
	 * @template T
	 *
	 * @param callable(\Doctrine\DBAL\Connection):T $callback
	 *
	 * @return T
	 */
	private function executeInSavepoint(\Doctrine\DBAL\Connection $connection, callable $callback): mixed
	{
		if (!$connection->isTransactionActive()) {
			return $callback($connection);
		}

		$savepoint = 'iikiti_merch_pins_sp';
		$connection->executeStatement('SAVEPOINT '.$savepoint);
		try {
			$result = $callback($connection);
			$connection->executeStatement('RELEASE SAVEPOINT '.$savepoint);

			return $result;
		} catch (\Throwable $e) {
			try {
				$connection->executeStatement('ROLLBACK TO SAVEPOINT '.$savepoint);
				$connection->executeStatement('RELEASE SAVEPOINT '.$savepoint);
			} catch (\Throwable) {
			}
			throw $e;
		}
	}
}
