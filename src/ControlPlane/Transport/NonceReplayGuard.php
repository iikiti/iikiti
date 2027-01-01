<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Transport;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Atomic replay-protection nonce store backed by `runtime_request_nonces`
 * (or `runtime_sso_nonces` for SSO assertion `jti` values).
 */
final readonly class NonceReplayGuard
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function consumeRequestNonce(string $senderId, string $nonce, int $ttlSeconds = 300): bool
	{
		$hash = hash('sha256', $senderId.':'.$nonce);
		$table = $this->tableNames->resolve('runtime_request_nonces');
		$expiresAt = new \DateTimeImmutable(sprintf('+%d seconds', max(60, $ttlSeconds)), new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$affected = $this->connection->executeStatement(
			sprintf('INSERT INTO %s (nonce_hash, expires_at) VALUES (:hash, :expiresAt) ON CONFLICT (nonce_hash) DO NOTHING', $table),
			['hash' => $hash, 'expiresAt' => $expiresAt],
		);

		return 1 === $affected;
	}

	public function consumeSsoJti(string $jti, int $ttlSeconds = 300): bool
	{
		$hash = hash('sha256', $jti);
		$table = $this->tableNames->resolve('runtime_sso_nonces');
		$expiresAt = new \DateTimeImmutable(sprintf('+%d seconds', max(60, $ttlSeconds)), new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$affected = $this->connection->executeStatement(
			sprintf('INSERT INTO %s (jti_hash, expires_at) VALUES (:hash, :expiresAt) ON CONFLICT (jti_hash) DO NOTHING', $table),
			['hash' => $hash, 'expiresAt' => $expiresAt],
		);

		return 1 === $affected;
	}

	public function pruneExpired(): int
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$deleted = 0;

		foreach (['runtime_request_nonces', 'runtime_sso_nonces', 'runtime_command_receipts'] as $name) {
			$table = $this->tableNames->resolve($name);
			$deleted += (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE expires_at < :now', $table),
				['now' => $now],
			);
		}

		return $deleted;
	}

	public function pruneControlPlaneExpired(): int
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$deleted = 0;

		foreach (['runtime_request_nonces', 'cp_enrollment_tokens', 'cp_sso_handoff_codes'] as $name) {
			$table = $this->tableNames->resolve($name);
			$deleted += (int) $this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE expires_at < :now', $table),
				['now' => $now],
			);
		}

		return $deleted;
	}
}
