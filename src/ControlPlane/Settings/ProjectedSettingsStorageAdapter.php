<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Settings;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Crypto\RuntimeKeyVault;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Read-only {@see SettingsStorageAdapterInterface} used on Remote Site Runtimes
 * when reading `SettingsScope::Application` settings from the local Control Plane
 * projection table.
 */
final readonly class ProjectedSettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const string KEY = 'control_plane_projected';

	public function __construct(
		private ProjectedSettingsRepository $repository,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
		private ?RuntimeKeyVault $keyVault = null,
	) {
	}

	public function key(): string
	{
		return self::KEY;
	}

	public function lock(SettingsSchema $schema, SettingsScope $scope, int $targetId): void
	{
		// Read-only adapter; no target lock acquired.
	}

	/**
	 * @return array<string, mixed>
	 */
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array
	{
		$projected = $this->repository->findByNamespace($schema->namespace);

		return $projected['payload'] ?? [];
	}

	/**
	 * Explicitly unseals `SiteScopedSecret` fields sealed to this runtime's
	 * X25519 public key. Private key material is zeroed immediately.
	 *
	 * @return array<string, string>
	 */
	public function readUnsealedSecrets(string $namespace): array
	{
		$projected = $this->repository->findByNamespace($namespace);
		if (
			null === $projected ||
			[] === $projected['sealedSecrets'] ||
			null === $this->connection ||
			null === $this->tableNames ||
			null === $this->keyVault
		) {
			return [];
		}

		$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT runtime_x25519_public_key, runtime_private_keys_sealed FROM %s WHERE id = 1', $linkTable),
		);
		if (!is_array($row) || !is_string($row['runtime_private_keys_sealed'] ?? null) || !is_string($row['runtime_x25519_public_key'] ?? null)) {
			return [];
		}

		$boxPk = base64_decode($row['runtime_x25519_public_key'], true);
		if (false === $boxPk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen($boxPk)) {
			return [];
		}

		$keys = $this->keyVault->unseal($row['runtime_private_keys_sealed']);
		$boxSk = base64_decode($keys['x25519'], true);
		sodium_memzero($keys['ed25519']);
		sodium_memzero($keys['x25519']);
		if (false === $boxSk || SODIUM_CRYPTO_BOX_SECRETKEYBYTES !== strlen($boxSk)) {
			return [];
		}

		$keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($boxSk, $boxPk);
		sodium_memzero($boxSk);

		$unsealed = [];
		try {
			foreach ($projected['sealedSecrets'] as $fieldKey => $cipherB64) {
				if ('' === $cipherB64) {
					continue;
				}
				$cipher = base64_decode($cipherB64, true);
				if (false === $cipher) {
					continue;
				}
				$plaintext = sodium_crypto_box_seal_open($cipher, $keypair);
				if (false !== $plaintext) {
					$unsealed[$fieldKey] = $plaintext;
				}
			}
		} finally {
			sodium_memzero($keypair);
		}

		return $unsealed;
	}

	public function write(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $values,
		array $rotatedSecretKeys = [],
		array $clearedSecretKeys = [],
	): void {
		throw new AccessDeniedHttpException('Projected application settings are read-only on a Site Runtime.');
	}
}
