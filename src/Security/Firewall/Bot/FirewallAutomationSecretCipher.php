<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Bot;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Protects automation secrets at rest.
 *
 * HMAC secrets are recoverable (needed to verify signatures) so new ciphertexts
 * are wrapped with {@see FirewallAutomationKeyring} (XChaCha20-Poly1305 with a
 * key ID prefix `v2.<keyId>.<wrapped>`) when configured, falling back cleanly
 * to legacy APP_SECRET libsodium secretbox for environments or unit tests without
 * a keyring. Header secrets are one-way SHA-256 digests.
 */
final readonly class FirewallAutomationSecretCipher
{
	private const KEY_CONTEXT = 'iikiti-fw-automation-v1:';
	private const ASSOCIATED_DATA = 'iikiti.fw.automation.hmac.v2';
	private const NONCE_BYTES = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

	public function __construct(
		#[Autowire('%kernel.secret%')]
		private string $applicationSecret = '',
		private ?FirewallAutomationKeyring $keyring = null,
		#[Autowire('%firewall_automation_allow_legacy%')]
		private bool $allowLegacyCiphertext = true,
	) {
	}

	/** Returns a SHA-256 digest for header-secret comparison. */
	public function hashHeaderSecret(string $secret): string
	{
		return hash('sha256', self::KEY_CONTEXT.'header:'.$secret);
	}

	/** Encrypts an HMAC secret using the versioned keyring when available. */
	public function encryptHmacSecret(string $secret, string $context = ''): string
	{
		if (null !== $this->keyring && $this->keyring->hasActiveKey()) {
			$keyId = $this->keyring->getActiveKeyId();

			return 'v2.'.self::base64UrlEncode($keyId).'.'.$this->keyring->wrap($secret, $this->associatedData($keyId, $context));
		}

		if ('' === $this->applicationSecret) {
			throw new \LogicException('A firewall automation keyring or APP_SECRET must be configured.');
		}

		$nonce = random_bytes(self::NONCE_BYTES);
		$cipher = sodium_crypto_secretbox($secret, $nonce, $this->legacyKey());

		return base64_encode($nonce.$cipher);
	}

	/** Decrypts a keyring-wrapped or legacy secretbox HMAC secret, or null on failure. */
	public function decryptHmacSecret(string $encoded, string $context = ''): ?string
	{
		$keyId = $this->activeKeyId($encoded);
		if (null !== $keyId) {
			if (null === $this->keyring) {
				return null;
			}
			$parts = explode('.', $encoded, 3);
			try {
				return $this->keyring->unwrap($keyId, $parts[2], $this->associatedData($keyId, $context));
			} catch (\UnexpectedValueException) {
				return null;
			}
		}

		if (!$this->allowLegacyCiphertext || '' === $this->applicationSecret) {
			return null;
		}

		$raw = base64_decode($encoded, true);
		if (false === $raw || strlen($raw) <= self::NONCE_BYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
			return null;
		}

		$nonce = substr($raw, 0, self::NONCE_BYTES);
		$cipher = substr($raw, self::NONCE_BYTES);
		$plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->legacyKey());

		return false === $plain ? null : $plain;
	}

	public function activeKeyId(string $encoded): ?string
	{
		if (!str_starts_with($encoded, 'v2.')) {
			return null;
		}
		$parts = explode('.', $encoded, 3);
		if (3 !== count($parts) || '' === $parts[1] || '' === $parts[2]) {
			return null;
		}

		$keyId = self::base64UrlDecode($parts[1]);

		return '' === $keyId ? null : $keyId;
	}

	private function associatedData(string $keyId, string $context = ''): string
	{
		return '' === $context ?
			self::ASSOCIATED_DATA.':'.$keyId :
			self::ASSOCIATED_DATA.':'.$keyId.':'.$context;
	}

	private function legacyKey(): string
	{
		return hash('sha256', self::KEY_CONTEXT.$this->applicationSecret, true);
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
