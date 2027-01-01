<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Crypto;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Crypto\ApplicationKeyRotatorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Secrets\SecretsKeyring;

/**
 * Seals and unseals Site Runtime Ed25519/X25519 private keys at rest using
 * {@see SecretsKeyring} (XChaCha20-Poly1305 AEAD), participating in
 * `iikiti:security:keys:rotate`.
 */
final readonly class RuntimeKeyVault implements ApplicationKeyRotatorInterface
{
	private const string ASSOCIATED_DATA = 'iikiti-runtime-private-keys-v1';

	public function __construct(
		private SecretsKeyring $secretsKeyring,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	public function getLabel(): string
	{
		return 'Runtime private keys vault';
	}

	/**
	 * @return string formatted as `<keyId>:<v1.wrapped>`
	 */
	public function seal(
		#[\SensitiveParameter]
		string $ed25519SecretKeyBase64,
		#[\SensitiveParameter]
		string $x25519SecretKeyBase64,
	): string {
		$plaintext = json_encode([
			'ed25519' => $ed25519SecretKeyBase64,
			'x25519' => $x25519SecretKeyBase64,
		], JSON_THROW_ON_ERROR);
		try {
			$keyId = $this->secretsKeyring->getActiveKeyId();
			$wrapped = $this->secretsKeyring->wrap($plaintext, self::ASSOCIATED_DATA);

			return $keyId.':'.$wrapped;
		} finally {
			sodium_memzero($plaintext);
		}
	}

	/**
	 * @return array{ed25519: string, x25519: string}
	 */
	public function unseal(
		#[\SensitiveParameter]
		string $sealed,
	): array {
		$sep = strpos($sealed, ':');
		if (false === $sep || 0 === $sep) {
			throw new \UnexpectedValueException('Sealed runtime private keys payload is malformed.');
		}
		$keyId = substr($sealed, 0, $sep);
		$wrapped = substr($sealed, $sep + 1);
		$plaintext = $this->secretsKeyring->unwrap($keyId, $wrapped, self::ASSOCIATED_DATA);
		try {
			$decoded = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
			if (!is_array($decoded) || !is_string($decoded['ed25519'] ?? null) || !is_string($decoded['x25519'] ?? null)) {
				throw new \UnexpectedValueException('Decrypted runtime private keys payload is invalid.');
			}

			return [
				'ed25519' => $decoded['ed25519'],
				'x25519' => $decoded['x25519'],
			];
		} finally {
			sodium_memzero($plaintext);
		}
	}

	public function rotate(): int
	{
		if (null === $this->connection || null === $this->tableNames) {
			return 0;
		}
		$table = $this->tableNames->resolve('runtime_control_plane_link');
		try {
			return $this->connection->transactional(function () use ($table): int {
				$row = $this->connection->fetchAssociative(
					sprintf('SELECT id, runtime_private_keys_sealed FROM %s WHERE id = 1 FOR UPDATE', $table),
				);
				if (!is_array($row) || !is_string($row['runtime_private_keys_sealed'] ?? null)) {
					return 0;
				}

				$current = $row['runtime_private_keys_sealed'];
				$activeKeyId = $this->secretsKeyring->getActiveKeyId();
				if (str_starts_with($current, $activeKeyId.':')) {
					return 0;
				}

				$keys = $this->unseal($current);
				try {
					$resealed = $this->seal($keys['ed25519'], $keys['x25519']);
				} finally {
					sodium_memzero($keys['ed25519']);
					sodium_memzero($keys['x25519']);
				}

				$this->connection->update($table, ['runtime_private_keys_sealed' => $resealed], ['id' => 1]);

				return 1;
			});
		} catch (\Throwable) {
			return 0;
		}
	}
}
