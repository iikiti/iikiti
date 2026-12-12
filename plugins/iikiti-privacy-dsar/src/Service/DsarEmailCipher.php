<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Crypto\ApplicationKeyRotatorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Secrets\SecretsKeyring;

/**
 * Encrypts DSAR subject emails with row-bound AEAD via {@see SecretsKeyring}
 * and computes domain-separated keyed HMAC blind indexes for deduplication
 * and rate limiting. Participates in `iikiti:security:keys:rotate`.
 */
final readonly class DsarEmailCipher implements ApplicationKeyRotatorInterface
{
	private const string HMAC_SUBKEY_DOMAIN = 'iikiti-privacy-dsar:email-hash:v1';

	public function __construct(
		private SecretsKeyring $keyring,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private string $appEnv = 'prod',
	) {
	}

	public function normalizeEmail(string $email): string
	{
		return mb_strtolower(trim($email));
	}

	/**
	 * @return array{ciphertext: string, keyId: string}
	 */
	public function encrypt(#[\SensitiveParameter] string $email, int $siteId, string $requestUuid): array
	{
		$normalized = $this->normalizeEmail($email);
		$keyId = $this->getActiveKeyIdOrFallback();
		if ('__dev_fallback__' === $keyId) {
			return [
				'ciphertext' => 'plain.'.base64_encode($normalized),
				'keyId' => $keyId,
			];
		}

		$aad = $this->buildAssociatedData($siteId, $requestUuid);

		return [
			'ciphertext' => $this->keyring->wrap($normalized, $aad),
			'keyId' => $keyId,
		];
	}

	public function decrypt(string $ciphertext, ?string $keyId, int $siteId, string $requestUuid): string
	{
		if ('__dev_fallback__' === $keyId && str_starts_with($ciphertext, 'plain.')) {
			if (!\in_array($this->appEnv, ['dev', 'test'], true)) {
				throw new \UnexpectedValueException('Unauthenticated dev fallback ciphertext is prohibited outside dev/test.');
			}
			$decoded = base64_decode(substr($ciphertext, 6), true);

			return false !== $decoded ? $decoded : '';
		}
		if (null === $keyId || '' === $keyId) {
			throw new \UnexpectedValueException('Missing key ID for encrypted DSAR subject email.');
		}

		return $this->keyring->unwrap($keyId, $ciphertext, $this->buildAssociatedData($siteId, $requestUuid));
	}

	/**
	 * @return array{hash: string, keyId: string}
	 */
	public function hashEmail(#[\SensitiveParameter] string $email): array
	{
		$normalized = $this->normalizeEmail($email);
		$keyId = $this->getActiveKeyIdOrFallback();
		if ('__dev_fallback__' === $keyId) {
			return [
				'hash' => hash('sha256', self::HMAC_SUBKEY_DOMAIN.':'.$normalized),
				'keyId' => $keyId,
			];
		}

		$rawKey = $this->keyring->getKey($keyId);
		$subkey = hash_hmac('sha256', self::HMAC_SUBKEY_DOMAIN, $rawKey, true);

		return [
			'hash' => hash_hmac('sha256', $normalized, $subkey),
			'keyId' => $keyId,
		];
	}

	/**
	 * Domain-separated SHA-256 hash for 256-bit CSPRNG verification and download bearer tokens.
	 * Independent of active keyring key so key rotation never invalidates in-flight tokens.
	 */
	public function hashToken(#[\SensitiveParameter] string $plainToken): string
	{
		return hash('sha256', 'iikiti-privacy-dsar:token:v1:'.$plainToken);
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Privacy DSAR Subject Emails & Blind Indexes';
	}

	#[\Override]
	public function rotate(): int
	{
		$activeKeyId = $this->keyring->getActiveKeyId();
		$table = $this->tableNames->resolve('dsar_requests');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, request_uuid, subject_email_encrypted, subject_email_key_id
				 FROM %s
				 WHERE subject_email_encrypted IS NOT NULL
				   AND (subject_email_key_id IS NULL OR subject_email_key_id != :activeKeyId
				        OR subject_email_hash_key_id IS NULL OR subject_email_hash_key_id != :activeKeyId)',
				$table,
			),
			['activeKeyId' => $activeKeyId],
		);

		$rotated = 0;
		foreach ($rows as $row) {
			$siteId = (int) $row['site_id'];
			$uuid = (string) $row['request_uuid'];
			$plain = $this->decrypt(
				(string) $row['subject_email_encrypted'],
				\is_string($row['subject_email_key_id']) ? $row['subject_email_key_id'] : null,
				$siteId,
				$uuid,
			);
			$reEncrypted = $this->encrypt($plain, $siteId, $uuid);
			$reHashed = $this->hashEmail($plain);

			$this->connection->executeStatement(
				sprintf(
					'UPDATE %s
					 SET subject_email_encrypted = :enc,
					     subject_email_key_id = :encKey,
					     subject_email_hash = :hash,
					     subject_email_hash_key_id = :hashKey,
					     updated_at = NOW()
					 WHERE id = :id',
					$table,
				),
				[
					'enc' => $reEncrypted['ciphertext'],
					'encKey' => $reEncrypted['keyId'],
					'hash' => $reHashed['hash'],
					'hashKey' => $reHashed['keyId'],
					'id' => (int) $row['id'],
				],
			);
			++$rotated;
		}

		return $rotated;
	}

	private function buildAssociatedData(int $siteId, string $requestUuid): string
	{
		return sprintf('dsar_request:%d:%s:subject_email', $siteId, $requestUuid);
	}

	private function getActiveKeyIdOrFallback(): string
	{
		try {
			return $this->keyring->getActiveKeyId();
		} catch (\LogicException $e) {
			if (!\in_array($this->appEnv, ['dev', 'test'], true)) {
				throw $e;
			}

			return '__dev_fallback__';
		}
	}
}
