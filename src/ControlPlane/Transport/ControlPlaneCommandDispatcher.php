<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Transport;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Claims pending/due `cp_runtime_commands` rows using `FOR UPDATE SKIP LOCKED`
 * and dispatches them over Ed25519-signed HTTP to Remote Site Runtimes with
 * exponential backoff retries.
 */
final readonly class ControlPlaneCommandDispatcher
{
	private const int MAX_ATTEMPTS = 8;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private RuntimeHttpClient $runtimeHttpClient,
		private ControlPlaneSigningKeyring $signingKeyring,
	) {
	}

	/**
	 * @return array{claimed: int, acked: int, retried: int, failed: int}
	 */
	public function dispatchDue(int $limit = 50): array
	{
		$commandsTable = $this->tableNames->resolve('cp_runtime_commands');
		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$nowSql = $now->format('Y-m-d H:i:sP');

		/** @var list<array<string, mixed>> $claimed */
		$claimed = $this->connection->transactional(function () use ($commandsTable, $runtimesTable, $nowSql, $limit): array {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					<<<'SQL'
						SELECT c.id, c.runtime_id, c.command_type, c.payload_json, c.attempt_count,
						       r.runtime_uuid, r.base_url, r.status AS runtime_status
						FROM %s c
						INNER JOIN %s r ON r.id = c.runtime_id
						WHERE c.status IN ('pending', 'dispatched')
						  AND (c.next_retry_at IS NULL OR c.next_retry_at <= :now)
						  AND r.status IN ('active', 'degraded')
						ORDER BY c.created_at ASC
						LIMIT %d
						FOR UPDATE OF c SKIP LOCKED
						SQL,
					$commandsTable,
					$runtimesTable,
					max(1, min(200, $limit)),
				),
				['now' => $nowSql],
			);

			foreach ($rows as $row) {
				$this->connection->update($commandsTable, [
					'status' => 'dispatched',
					'attempt_count' => ((int) $row['attempt_count']) + 1,
				], ['id' => (string) $row['id']]);
			}

			return $rows;
		});

		$acked = 0;
		$retried = 0;
		$failed = 0;

		foreach ($claimed as $row) {
			$commandId = (string) $row['id'];
			$attempt = ((int) $row['attempt_count']) + 1;
			$payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);

			try {
				$response = $this->runtimeHttpClient->sendSignedWithKeyring(
					'POST',
					rtrim((string) $row['base_url'], '/').'/_cp/runtime/commands',
					'control_plane',
					(string) $row['runtime_uuid'],
					$this->signingKeyring,
					[
						'commandId' => $commandId,
						'commandType' => (string) $row['command_type'],
						'payload' => is_array($payload) ? $payload : [],
					],
				);

				if ($response['status'] >= 200 && $response['status'] < 300) {
					$this->connection->update($commandsTable, [
						'status' => 'acked',
						'last_error' => null,
						'acked_at' => $nowSql,
					], ['id' => $commandId]);
					++$acked;
					continue;
				}

				$this->recordFailure($commandsTable, $commandId, $attempt, $now, sprintf('HTTP %d', $response['status']));
				$attempt >= self::MAX_ATTEMPTS ? ++$failed : ++$retried;
			} catch (\Throwable $e) {
				$this->recordFailure($commandsTable, $commandId, $attempt, $now, $e->getMessage());
				$attempt >= self::MAX_ATTEMPTS ? ++$failed : ++$retried;
			}
		}

		return [
			'claimed' => count($claimed),
			'acked' => $acked,
			'retried' => $retried,
			'failed' => $failed,
		];
	}

	private function recordFailure(string $commandsTable, string $commandId, int $attempt, \DateTimeImmutable $now, string $error): void
	{
		if ($attempt >= self::MAX_ATTEMPTS) {
			$this->connection->update($commandsTable, [
				'status' => 'failed',
				'last_error' => substr($error, 0, 1000),
			], ['id' => $commandId]);

			return;
		}

		$backoffSeconds = min(3600, (int) (15 * (2 ** min(8, $attempt - 1))));
		$nextRetry = $now->modify(sprintf('+%d seconds', $backoffSeconds))->format('Y-m-d H:i:sP');
		$this->connection->update($commandsTable, [
			'status' => 'pending',
			'next_retry_at' => $nextRetry,
			'last_error' => substr($error, 0, 1000),
		], ['id' => $commandId]);
	}
}
