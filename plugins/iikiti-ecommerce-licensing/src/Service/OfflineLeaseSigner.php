<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Entity\LicenseSigningKey;

/**
 * Manages per-site Ed25519 signing keys (lazy provisioning + rotation) and signs/verifies
 * compact offline lease tokens (<base64url(payload)>.<base64url(signature)>).
 */
final class OfflineLeaseSigner
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly LicenseKeyService $keyService,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * Returns the active Ed25519 signing key for a site, lazily creating one under an
	 * advisory-locked transaction when none exists.
	 */
	public function ensureActiveKey(int $siteId): LicenseSigningKey
	{
		$existing = $this->entityManager->getRepository(LicenseSigningKey::class)->findOneBy([
			'siteId' => $siteId,
			'status' => LicenseSigningKey::STATUS_ACTIVE,
		]);
		if ($existing instanceof LicenseSigningKey) {
			return $existing;
		}

		return $this->entityManager->wrapInTransaction(function () use ($siteId): LicenseSigningKey {
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => sprintf('ecom_lic_key:%d', $siteId)],
			);

			$existing = $this->entityManager->getRepository(LicenseSigningKey::class)->findOneBy([
				'siteId' => $siteId,
				'status' => LicenseSigningKey::STATUS_ACTIVE,
			]);
			if ($existing instanceof LicenseSigningKey) {
				return $existing;
			}

			return $this->createKeyEntity($siteId);
		});
	}

	/**
	 * Rotates signing keys: existing active -> verify_only, existing verify_only -> retired,
	 * and creates a fresh active Ed25519 keypair.
	 */
	public function rotate(int $siteId, string $actorType = 'user'): LicenseSigningKey
	{
		$newKey = $this->entityManager->wrapInTransaction(function () use ($siteId): LicenseSigningKey {
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => sprintf('ecom_lic_key:%d', $siteId)],
			);

			/** @var list<LicenseSigningKey> $keys */
			$keys = $this->entityManager->getRepository(LicenseSigningKey::class)->findBy([
				'siteId' => $siteId,
			]);
			foreach ($keys as $key) {
				if (LicenseSigningKey::STATUS_VERIFY_ONLY === $key->getStatus()) {
					$key->setStatus(LicenseSigningKey::STATUS_RETIRED);
				} elseif (LicenseSigningKey::STATUS_ACTIVE === $key->getStatus()) {
					$key->setStatus(LicenseSigningKey::STATUS_VERIFY_ONLY);
				}
			}

			return $this->createKeyEntity($siteId);
		});

		$this->auditRecorder->record(
			summary: sprintf('Rotated Ed25519 license signing key (new kid: %s)', $newKey->getKid()),
			action: 'ecom_lic_key_rotated',
			objectType: 'ecommerce_license_signing_key',
			objectId: $newKey->getId(),
			afterState: ['kid' => $newKey->getKid(), 'status' => $newKey->getStatus()],
			siteId: $siteId,
			actorType: $actorType,
		);

		return $newKey;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function getPublicKeys(int $siteId): array
	{
		/** @var list<LicenseSigningKey> $keys */
		$keys = $this->entityManager->getRepository(LicenseSigningKey::class)->findBy(
			[
				'siteId' => $siteId,
				'status' => [LicenseSigningKey::STATUS_ACTIVE, LicenseSigningKey::STATUS_VERIFY_ONLY],
			],
			['createdAt' => 'DESC'],
		);

		return array_map(static fn (LicenseSigningKey $key): array => $key->toPublicJwk(), $keys);
	}

	/**
	 * Signs a compact Ed25519 offline lease token for an active/grace license.
	 */
	public function signLease(
		License $license,
		LicensePolicy $policy,
		?string $fingerprintHash,
		?int $ttlSeconds = null,
	): string {
		$effectiveTtl = $ttlSeconds ?? $policy->getOfflineLeaseTtlSeconds();
		if ($effectiveTtl <= 0) {
			throw new \LogicException('Cannot sign an offline lease when offline_lease_ttl_seconds is 0.');
		}

		$signingKey = $this->ensureActiveKey($license->getSiteId());
		$secretKey = $this->keyService->unwrapSigningPrivateKey(
			$signingKey->getSiteId(),
			$signingKey->getKid(),
			$signingKey->getEncryptionKeyId(),
			$signingKey->getPrivateKeyCiphertext(),
		);

		$now = time();
		$exp = $now + $effectiveTtl;
		if (null !== $license->getExpiresAt()) {
			$licenseExp = $license->getExpiresAt()->getTimestamp();
			if (License::STATE_GRACE_PERIOD === $license->getState() && null !== $license->getGraceUntil()) {
				$licenseExp = $license->getGraceUntil()->getTimestamp();
			}
			$exp = min($exp, $licenseExp);
		}

		$payload = [
			'kid' => $signingKey->getKid(),
			'lic_id' => $license->getId(),
			'site_id' => $license->getSiteId(),
			'product_id' => $policy->getProductId(),
			'variant_id' => $policy->getVariantId(),
			'fp_hash' => $fingerprintHash,
			'seats_used' => $license->getActiveSeatsCount(),
			'max_seats' => $license->getMaxSeats(),
			'state' => $license->getState(),
			'entitlements' => $license->getEntitlementsJson(),
			'iat' => $now,
			'exp' => $exp,
		];

		$payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$payloadB64 = self::base64UrlEncode($payloadJson);
		if ('' === $secretKey) {
			throw new \RuntimeException('Ed25519 signing secret key is empty.');
		}
		$signature = sodium_crypto_sign_detached($payloadB64, $secretKey);

		return $payloadB64.'.'.self::base64UrlEncode($signature);
	}

	/**
	 * Verifies an offline lease token against a base64url-encoded Ed25519 public key.
	 *
	 * @return array<string, mixed>|null decoded payload when signature and expiration are valid, null otherwise
	 */
	public function verifyLease(string $token, string $publicKeyB64, ?\DateTimeImmutable $now = null): ?array
	{
		$parts = explode('.', $token);
		if (2 !== count($parts) || '' === $parts[0] || '' === $parts[1]) {
			return null;
		}

		$signature = self::base64UrlDecode($parts[1]);
		$publicKey = self::base64UrlDecode($publicKeyB64);
		if (
			null === $signature ||
			null === $publicKey ||
			SODIUM_CRYPTO_SIGN_BYTES !== strlen($signature) ||
			SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen($publicKey)
		) {
			return null;
		}

		if (!sodium_crypto_sign_verify_detached($signature, $parts[0], $publicKey)) {
			return null;
		}

		$payloadJson = self::base64UrlDecode($parts[0]);
		if (null === $payloadJson) {
			return null;
		}

		try {
			$decoded = json_decode($payloadJson, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		if (!is_array($decoded)) {
			return null;
		}

		$checkTs = ($now ?? new \DateTimeImmutable())->getTimestamp();
		if (!isset($decoded['exp']) || !is_int($decoded['exp']) || $decoded['exp'] < $checkTs) {
			return null;
		}

		/** @var array<string, mixed> $decoded */
		return $decoded;
	}

	public static function base64UrlEncode(string $raw): string
	{
		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}

	public static function base64UrlDecode(string $encoded): ?string
	{
		$padded = strtr($encoded, '-_', '+/');
		$remainder = strlen($padded) % 4;
		if ($remainder > 0) {
			$padded .= str_repeat('=', 4 - $remainder);
		}
		$decoded = base64_decode($padded, true);

		return false === $decoded ? null : $decoded;
	}

	private function createKeyEntity(int $siteId): LicenseSigningKey
	{
		$keypair = sodium_crypto_sign_keypair();
		$publicKey = sodium_crypto_sign_publickey($keypair);
		$secretKey = sodium_crypto_sign_secretkey($keypair);
		$kid = 'k_'.bin2hex(random_bytes(8));

		$wrapped = $this->keyService->wrapSigningPrivateKey($siteId, $kid, $secretKey);
		$entity = new LicenseSigningKey(
			siteId: $siteId,
			kid: $kid,
			publicKeyB64: self::base64UrlEncode($publicKey),
			encryptionKeyId: $wrapped['encryptionKeyId'],
			privateKeyCiphertext: $wrapped['ciphertext'],
			status: LicenseSigningKey::STATUS_ACTIVE,
		);

		$this->entityManager->persist($entity);
		$this->entityManager->flush();

		return $entity;
	}
}
