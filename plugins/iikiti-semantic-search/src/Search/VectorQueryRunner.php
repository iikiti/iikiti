<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Search;

use Doctrine\DBAL\Connection;
use iikiti\Extension\SemanticSearch\Service\VectorCapabilityStatus;

/**
 * Runs a pgvector HNSW query inside a savepoint/transaction with
 * `SET LOCAL hnsw.ef_search` and optional `hnsw.iterative_scan = relaxed_order`.
 */
final readonly class VectorQueryRunner
{
	/**
	 * @template T
	 *
	 * @param callable(Connection): T $callback
	 *
	 * @return T
	 */
	public function run(
		Connection $connection,
		int $efSearch,
		VectorCapabilityStatus $capability,
		string $savepointName,
		callable $callback,
	): mixed {
		$startedTransaction = false;
		$activeSavepoint = null;

		try {
			if ($connection->isTransactionActive()) {
				if ($connection->getDatabasePlatform()->supportsSavepoints()) {
					$activeSavepoint = $savepointName;
					$connection->createSavepoint($activeSavepoint);
				}
			} else {
				$connection->beginTransaction();
				$startedTransaction = true;
			}

			$boundedEf = max(100, min(1000, $efSearch));
			$connection->executeStatement(sprintf('SET LOCAL hnsw.ef_search = %d', $boundedEf));
			if ($capability->iterativeScanSupported) {
				$connection->executeStatement('SET LOCAL hnsw.iterative_scan = relaxed_order');
			}

			$result = $callback($connection);

			if (null !== $activeSavepoint) {
				$connection->releaseSavepoint($activeSavepoint);
			} elseif ($startedTransaction && $connection->isTransactionActive()) {
				$connection->commit();
			}

			return $result;
		} catch (\Throwable $exception) {
			if (null !== $activeSavepoint) {
				try {
					$connection->rollbackSavepoint($activeSavepoint);
				} catch (\Throwable) {
				}
			} elseif ($startedTransaction && $connection->isTransactionActive()) {
				try {
					$connection->rollBack();
				} catch (\Throwable) {
				}
			}

			throw $exception;
		}
	}
}
