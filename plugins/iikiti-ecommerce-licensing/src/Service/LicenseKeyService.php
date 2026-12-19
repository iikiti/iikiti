<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Service;

use iikiti\CMS\Secrets\SecretsKeyring;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;

/**
 * Generates, canonicalizes, domain-separately hashes, and AEAD-encrypts software license keys.
 *
 * Uses HKDF-SHA256 subkeys derived from ApplicationKeyring / SecretsKeyring per purpose and site
 * so keyring rotation never breaks existing license lookups or device fingerprint matching.
 */
final readonly class LicenseKeyService
{
	private const string CROCKFORD_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
	private const int KEY_CHAR_COUNT = 20; // 100 bits of entropy (20 * 5 bits)

	public function __construct(
		private SecretsKeyring $keyring,
	) {
	}

	/**
	 * Generates a 100-bit CSPRNG Crockford Base32 key formatted as PREFIX-XXXX-XXXX-XXXX-XXXX-XXXX.
	 *
	 * @return array{rawKey: string, canonicalKey: string, keyHash: string, hashKeyId: string, encryptionKeyId: string, keyCiphertext: string, keyLast4: string}
	 */
	public function generate(int $siteId, int $policyId, string $prefix = 'LIC'): array
	{
		$normalizedPrefix = LicensePolicy::normalizePrefix($prefix);
		$bytes = random_bytes(self::KEY_CHAR_COUNT);
		$chars = '';
		for ($i = 0; $i < self::KEY_CHAR_COUNT; ++$i) {
			$chars .= self::CROCKFORD_ALPHABET[ord($bytes[$i]) & 31];
		}

		$groups = str_split($chars, 4);
		$rawKey = $normalizedPrefix.'-'.implode('-', $groups);
		$canonicalKey = $this->canonicalize($rawKey);
		$activeKeyId = $this->keyring->getActiveKeyId();
		$keyHash = $this->hashWithKeyId($activeKeyId, $siteId, 'license_key', $canonicalKey);
		$aad = self::licenseAad($siteId, $policyId);
		$ciphertext = $this->keyring->wrap($rawKey, $aad);

		return [
			'rawKey' => $rawKey,
			'canonicalKey' => $canonicalKey,
			'keyHash' => $keyHash,
			'hashKeyId' => $activeKeyId,
			'encryptionKeyId' => $activeKeyId,
			'keyCiphertext' => $ciphertext,
			'keyLast4' => substr($chars, -4),
		];
	}

	public function canonicalize(#[\SensitiveParameter] string $rawKey): string
	{
		$upper = strtoupper(trim($rawKey));
		$stripped = (string) preg_replace('/[^A-Z0-9]/', '', $upper);

		// Crockford Base32 ambiguity normalization: I/L -> 1, O -> 0
		return strtr($stripped, ['I' => '1', 'L' => '1', 'O' => '0']);
	}

	/**
	 * Computes the active-key HMAC-SHA256 hash using an HKDF-derived subkey.
	 */
	public function hashLicenseKey(int $siteId, #[\SensitiveParameter] string $rawKey): string
	{
		$canonical = $this->canonicalize($rawKey);

		return $this->hashWithKeyId($this->keyring->getActiveKeyId(), $siteId, 'license_key', $canonical);
	}

	/**
	 * Returns rotation-safe candidate hashes across all configured keyring keys.
	 *
	 * @return list<string>
	 */
	public function candidateLicenseKeyHashes(int $siteId, #[\SensitiveParameter] string $rawKey): array
	{
		$canonical = $this->canonicalize($rawKey);
		if ('' === $canonical) {
			return [];
		}

		$hashes = [];
		foreach ($this->keyring->getKeyIds() as $keyId) {
			$hashes[] = $this->hashWithKeyId($keyId, $siteId, 'license_key', $canonical);
		}

		return array_values(array_unique($hashes));
	}

	public function hashFingerprint(int $siteId, string $fingerprint): string
	{
		$normalized = strtolower(trim($fingerprint));

		return $this->hashWithKeyId($this->keyring->getActiveKeyId(), $siteId, 'fingerprint', $normalized);
	}

	/**
	 * @return list<string>
	 */
	public function candidateFingerprintHashes(int $siteId, string $fingerprint): array
	{
		$normalized = strtolower(trim($fingerprint));
		if ('' === $normalized) {
			return [];
		}

		$hashes = [];
		foreach ($this->keyring->getKeyIds() as $keyId) {
			$hashes[] = $this->hashWithKeyId($keyId, $siteId, 'fingerprint', $normalized);
		}

		return array_values(array_unique($hashes));
	}

	public function hashClientIp(int $siteId, ?string $ip): ?string
	{
		if (null === $ip || '' === trim($ip)) {
			return null;
		}

		return $this->hashWithKeyId($this->keyring->getActiveKeyId(), $siteId, 'client_ip', trim($ip));
	}

	public function decryptLicenseKey(int $siteId, int $policyId, string $encryptionKeyId, string $ciphertext): string
	{
		return $this->keyring->unwrap($encryptionKeyId, $ciphertext, self::licenseAad($siteId, $policyId));
	}

	/**
	 * @return array{encryptionKeyId: string, ciphertext: string}
	 */
	public function wrapSigningPrivateKey(int $siteId, string $kid, #[\SensitiveParameter] string $secretKeyBytes): array
	{
		$activeKeyId = $this->keyring->getActiveKeyId();
		$ciphertext = $this->keyring->wrap(base64_encode($secretKeyBytes), self::signingKeyAad($siteId, $kid));

		return [
			'encryptionKeyId' => $activeKeyId,
			'ciphertext' => $ciphertext,
		];
	}

	public function unwrapSigningPrivateKey(int $siteId, string $kid, string $encryptionKeyId, string $ciphertext): string
	{
		$decoded = base64_decode(
			$this->keyring->unwrap($encryptionKeyId, $ciphertext, self::signingKeyAad($siteId, $kid)),
			true,
		);
		if (false === $decoded || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen($decoded)) {
			throw new \UnexpectedValueException('Stored Ed25519 signing key material is invalid.');
		}

		return $decoded;
	}

	public static function licenseAad(int $siteId, int $policyId): string
	{
		return sprintf('ecommerce_license:%d:%d', $siteId, $policyId);
	}

	public static function signingKeyAad(int $siteId, string $kid): string
	{
		return sprintf('ecommerce_license_signing_key:%d:%s', $siteId, $kid);
	}

	private function hashWithKeyId(string $keyId, int $siteId, string $purpose, #[\SensitiveParameter] string $value): string
	{
		$keyMaterial = $this->keyring->getKey($keyId);
		$subkey = hash_hkdf('sha256', $keyMaterial, 32, sprintf('iikiti-ecommerce-licensing:%s:%d', $purpose, $siteId));

		return hash_hmac('sha256', $value, $subkey);
	}
}
