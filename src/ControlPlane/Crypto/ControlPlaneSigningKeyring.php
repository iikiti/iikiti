<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Crypto;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Purpose-specific Ed25519 signing keyring for Control Plane envelopes and SSO
 * assertions (`CONTROL_PLANE_SIGNING_KEYRING` + `CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID`).
 *
 * Strictly separate from `BACKUP_SIGNING_KEY` and `INSTANCE_SIGNING_KEY`.
 */
final readonly class ControlPlaneSigningKeyring
{
	/** @var array<string, string> kid => raw 64-byte Ed25519 secret key */
	private array $secretKeys;

	/** @var array<string, string> kid => raw 32-byte Ed25519 public key */
	private array $publicKeys;

	/**
	 * @param array<mixed, mixed> $encodedKeys kid => base64-encoded 64-byte Ed25519 secret key
	 */
	public function __construct(
		#[Autowire('%control_plane_signing_keyring%')]
		#[\SensitiveParameter]
		array $encodedKeys = [],
		#[Autowire('%control_plane_signing_active_key_id%')]
		private string $activeKeyId = '',
	) {
		$secretKeys = [];
		$publicKeys = [];

		foreach ($encodedKeys as $kid => $encoded) {
			if (!is_string($kid) || 1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $kid) || !is_string($encoded)) {
				throw new \InvalidArgumentException('Control Plane signing keyring configuration is invalid.');
			}
			$decoded = base64_decode($encoded, true);
			if (false === $decoded || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen($decoded)) {
				throw new \InvalidArgumentException(sprintf('Control Plane signing key "%s" must be a base64-encoded 64-byte Ed25519 secret key.', $kid));
			}
			$secretKeys[$kid] = $decoded;
			$publicKeys[$kid] = sodium_crypto_sign_publickey_from_secretkey($decoded);
		}

		if ([] !== $secretKeys && '' === trim($this->activeKeyId)) {
			throw new \InvalidArgumentException('CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID is required when CONTROL_PLANE_SIGNING_KEYRING is configured.');
		}
		if ('' !== trim($this->activeKeyId) && !isset($secretKeys[$this->activeKeyId])) {
			throw new \InvalidArgumentException('CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID is not present in CONTROL_PLANE_SIGNING_KEYRING.');
		}

		$this->secretKeys = $secretKeys;
		$this->publicKeys = $publicKeys;
	}

	public function isConfigured(): bool
	{
		return '' !== trim($this->activeKeyId) && isset($this->secretKeys[$this->activeKeyId]);
	}

	public function getActiveKeyId(): string
	{
		if (!$this->isConfigured()) {
			throw new \LogicException('Control Plane signing keyring is not configured.');
		}

		return $this->activeKeyId;
	}

	public function getActiveSecretKey(): string
	{
		return $this->secretKeys[$this->getActiveKeyId()];
	}

	/**
	 * Signs a message with the active Ed25519 key without exposing raw secret
	 * key bytes to callers.
	 *
	 * @return array{signature: string, kid: string}
	 */
	public function sign(string $message): array
	{
		$kid = $this->getActiveKeyId();
		$secretKey = $this->secretKeys[$kid];

		return [
			'signature' => base64_encode(sodium_crypto_sign_detached($message, $secretKey)),
			'kid' => $kid,
		];
	}

	public function getPublicKeyBase64(string $kid): string
	{
		$pk = $this->publicKeys[$kid] ?? throw new \UnexpectedValueException(sprintf('Unknown Control Plane signing key ID "%s".', $kid));

		return base64_encode($pk);
	}

	/**
	 * @return array<string, string> kid => base64-encoded Ed25519 public key
	 */
	public function exportPublicKeysBase64(): array
	{
		$result = [];
		foreach ($this->publicKeys as $kid => $pk) {
			$result[$kid] = base64_encode($pk);
		}

		return $result;
	}

	/**
	 * @return array{kid: string, publicKeyBase64: string, secretKeyBase64: string}
	 */
	public static function generateKeypair(string $kid = 'k1'): array
	{
		$kp = sodium_crypto_sign_keypair();
		$sk = sodium_crypto_sign_secretkey($kp);
		$pk = sodium_crypto_sign_publickey($kp);
		$result = [
			'kid' => $kid,
			'publicKeyBase64' => base64_encode($pk),
			'secretKeyBase64' => base64_encode($sk),
		];
		sodium_memzero($sk);
		sodium_memzero($kp);

		return $result;
	}
}
