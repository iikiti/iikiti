<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Crypto\ApplicationKeyRotatorInterface;
use iikiti\CMS\Crypto\TransferCredentialKeyring;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Encrypts transient Drupal JSON:API credentials at rest using core's
 * TransferCredentialKeyring with AAD bound to (siteId, runId).
 */
final class ImportCredentialVault implements ApplicationKeyRotatorInterface
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly TransferCredentialKeyring $keyring,
	) {
	}

	public function store(int $siteId, int $runId, #[\SensitiveParameter] string $authHeader): void
	{
		if ('' === trim($authHeader) || strlen($authHeader) > 4096) {
			throw new \InvalidArgumentException('A valid remote authorization credential is required (1–4096 bytes).');
		}
		$keyId = $this->keyring->getActiveKeyId();
		$encrypted = 'v1.'.self::base64UrlEncode($keyId).'.'.$this->keyring->wrap($authHeader, $this->associatedData($siteId, $runId));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		$this->connection->executeStatement(
			$this->tableNames->qualifySql(
				'INSERT INTO import_run_credentials (run_id, encrypted_payload, updated_at) '.
				'VALUES (:runId, :payload, :now) '.
				'ON CONFLICT (run_id) DO UPDATE SET encrypted_payload = EXCLUDED.encrypted_payload, updated_at = EXCLUDED.updated_at',
			),
			['runId' => $runId, 'payload' => $encrypted, 'now' => $now],
		);
	}

	public function get(int $siteId, int $runId): ?string
	{
		$stored = $this->connection->fetchOne(
			$this->tableNames->qualifySql('SELECT encrypted_payload FROM import_run_credentials WHERE run_id = :runId'),
			['runId' => $runId],
		);
		if (!is_string($stored) || '' === $stored) {
			return null;
		}

		return $this->decrypt($siteId, $runId, $stored);
	}

	public function delete(int $runId): void
	{
		$this->connection->executeStatement(
			$this->tableNames->qualifySql('DELETE FROM import_run_credentials WHERE run_id = :runId'),
			['runId' => $runId],
		);
	}

	/**
	 * Deletes all vaulted credentials belonging to import runs whose `expires_at`
	 * is earlier than `$cutoff`, regardless of `staging_dir` or run status.
	 */
	public function pruneExpired(\DateTimeImmutable $cutoff): int
	{
		return (int) $this->connection->executeStatement(
			$this->tableNames->qualifySql(
				'DELETE FROM import_run_credentials c '.
				'USING import_runs r '.
				'WHERE c.run_id = r.id AND r.expires_at < :cutoff',
			),
			['cutoff' => $cutoff->format('Y-m-d H:i:sP')],
		);
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'importer run credentials';
	}

	#[\Override]
	public function rotate(): int
	{
		$rows = $this->connection->fetchAllAssociative(
			$this->tableNames->qualifySql(
				'SELECT c.run_id, c.encrypted_payload, r.site_id '.
				'FROM import_run_credentials c '.
				'INNER JOIN import_runs r ON r.id = c.run_id',
			),
		);
		if ([] === $rows) {
			return 0;
		}
		$activeKeyId = $this->keyring->getActiveKeyId();
		$changed = 0;
		foreach ($rows as $row) {
			$runId = (int) ($row['run_id'] ?? 0);
			$siteId = (int) ($row['site_id'] ?? 0);
			$stored = $row['encrypted_payload'] ?? null;
			if ($runId <= 0 || !is_string($stored)) {
				continue;
			}
			$currentKeyId = $this->extractKeyId($stored);
			if ($currentKeyId === $activeKeyId) {
				continue;
			}
			$plaintext = $this->decrypt($siteId, $runId, $stored);
			try {
				$this->store($siteId, $runId, $plaintext);
				++$changed;
			} finally {
				sodium_memzero($plaintext);
			}
		}

		return $changed;
	}

	private function decrypt(int $siteId, int $runId, string $stored): string
	{
		if (!str_starts_with($stored, 'v1.')) {
			throw new \UnexpectedValueException('Stored importer credentials have an unsupported envelope version.');
		}
		$parts = explode('.', $stored, 3);
		if (3 !== count($parts) || '' === $parts[1] || '' === $parts[2]) {
			throw new \UnexpectedValueException('Stored importer credentials are malformed.');
		}
		$keyId = self::base64UrlDecode($parts[1]);
		if ('' === $keyId) {
			throw new \UnexpectedValueException('Stored importer credentials have an invalid key identifier.');
		}

		return $this->keyring->unwrap($keyId, $parts[2], $this->associatedData($siteId, $runId));
	}

	private function extractKeyId(string $stored): ?string
	{
		if (!str_starts_with($stored, 'v1.')) {
			return null;
		}
		$parts = explode('.', $stored, 3);

		if (3 !== count($parts)) {
			return null;
		}
		$decoded = self::base64UrlDecode($parts[1]);

		return '' !== $decoded ? $decoded : null;
	}

	private function associatedData(int $siteId, int $runId): string
	{
		return "iikiti-importer-credential-v1\0".$siteId."\0".$runId;
	}

	private static function base64UrlEncode(string $value): string
	{
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}

	private static function base64UrlDecode(string $value): string
	{
		$decoded = base64_decode(strtr($value, '-_', '+/'), true);

		return false === $decoded ? '' : $decoded;
	}
}
