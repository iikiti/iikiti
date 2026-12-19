<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Crypto;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\CMS\Secrets\SiteMasterKeyManager;

/**
 * Encrypts and decrypts Web Push secret material (VAPID private keys and
 * subscriber auth tokens) using XChaCha20-Poly1305 AEAD keyed by the
 * site's master key from {@see SiteMasterKeyManager}.
 */
final readonly class WebPushSecretCipher
{
	private const int ENVELOPE_VERSION = 1;

	public function __construct(
		private SiteMasterKeyManager $masterKeys,
		private SecretsKeyring $keyring,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EntityManagerInterface $entityManager,
	) {
	}

	public function encrypt(int $siteId, string $purpose, #[\SensitiveParameter] string $plaintext): string
	{
		$masterKey = $this->findOrCreateSiteMasterKeyAtomically($siteId);

		try {
			$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
			$aad = $this->associatedData($siteId, $purpose);
			$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $masterKey);
		} finally {
			sodium_memzero($masterKey);
			sodium_memzero($plaintext);
		}

		return json_encode([
			'v' => self::ENVELOPE_VERSION,
			'n' => base64_encode($nonce),
			'c' => base64_encode($ciphertext),
		], JSON_THROW_ON_ERROR);
	}

	public function decrypt(int $siteId, string $purpose, string $envelope): string
	{
		try {
			$decoded = json_decode($envelope, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new \UnexpectedValueException('Invalid Web Push secret envelope JSON.', 0, $e);
		}

		if (
			!is_array($decoded) ||
			self::ENVELOPE_VERSION !== ($decoded['v'] ?? null) ||
			!is_string($decoded['n'] ?? null) ||
			!is_string($decoded['c'] ?? null)
		) {
			throw new \UnexpectedValueException('Invalid Web Push secret envelope structure.');
		}

		$nonce = base64_decode($decoded['n'], true);
		$ciphertext = base64_decode($decoded['c'], true);
		if (
			false === $nonce ||
			SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES !== strlen($nonce) ||
			false === $ciphertext ||
			strlen($ciphertext) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES
		) {
			throw new \UnexpectedValueException('Invalid Web Push secret envelope payload.');
		}

		$siteRef = $this->entityManager->getReference(Site::class, $siteId);
		if (!$siteRef instanceof Site) {
			throw new \RuntimeException(sprintf('Unable to resolve Site reference for id %d.', $siteId));
		}

		// Fail closed on decrypt: never mint a new master key when decrypting.
		$masterKey = $this->masterKeys->findFor($siteRef);
		if (null === $masterKey) {
			throw new \UnexpectedValueException('Required site master key is unavailable.');
		}

		try {
			$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
				$ciphertext,
				$this->associatedData($siteId, $purpose),
				$nonce,
				$masterKey,
			);
			if (false === $plaintext) {
				throw new \UnexpectedValueException('Web Push secret authentication failed.');
			}

			return $plaintext;
		} finally {
			sodium_memzero($masterKey);
		}
	}

	/**
	 * Initializes a missing SecretSiteKey atomically via DBAL INSERT ... ON CONFLICT DO NOTHING
	 * so concurrent requests never race or trigger a blanket ORM UnitOfWork flush.
	 */
	private function findOrCreateSiteMasterKeyAtomically(int $siteId): string
	{
		$siteRef = $this->entityManager->getReference(Site::class, $siteId);
		if (!$siteRef instanceof Site) {
			throw new \RuntimeException(sprintf('Unable to resolve Site reference for id %d.', $siteId));
		}

		$existing = $this->masterKeys->findFor($siteRef);
		if (null !== $existing) {
			return $existing;
		}

		$scopeKey = 'site:'.$siteId;
		$keyAad = 'iikiti-site-master-v1'."\0".$scopeKey;
		$candidate = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
		$keysTable = $this->tableNames->resolve('secret_site_keys');

		try {
			$wrappingKeyId = $this->keyring->getActiveKeyId();
			$wrapped = $this->keyring->wrap($candidate, $keyAad);
			$inserted = $this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (scope_key, site_id, wrapped_master_key, wrapping_key_id, updated_at)
					 VALUES (:scopeKey, :siteId, :wrapped, :keyId, NOW())
					 ON CONFLICT (scope_key) DO NOTHING',
					$keysTable,
				),
				[
					'scopeKey' => $scopeKey,
					'siteId' => $siteId,
					'wrapped' => $wrapped,
					'keyId' => $wrappingKeyId,
				],
			);

			if (1 === $inserted) {
				$winner = $candidate;
				$candidate = '';

				return $winner;
			}
		} finally {
			if ('' !== $candidate) {
				sodium_memzero($candidate);
			}
		}

		$row = $this->connection->fetchAssociative(
			sprintf('SELECT wrapped_master_key, wrapping_key_id FROM %s WHERE scope_key = :scopeKey', $keysTable),
			['scopeKey' => $scopeKey],
		);
		if (false === $row) {
			throw new \RuntimeException(sprintf('Failed to initialize or read master key for site %d.', $siteId));
		}

		return $this->keyring->unwrap((string) $row['wrapping_key_id'], (string) $row['wrapped_master_key'], $keyAad);
	}

	private function associatedData(int $siteId, string $purpose): string
	{
		return sprintf('web_push:%s:%d', $purpose, $siteId);
	}
}
