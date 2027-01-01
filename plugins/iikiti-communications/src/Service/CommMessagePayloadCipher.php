<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * AEAD envelope cipher (XChaCha20-Poly1305) for temporary encrypted outbound email copies
 * stored in comm_messages.payload_encrypted. Fails closed if key material is missing.
 */
final readonly class CommMessagePayloadCipher
{
	private const int ENVELOPE_VERSION = 1;

	public function __construct(
		#[Autowire('%kernel.secret%')]
		#[\SensitiveParameter]
		private string $appSecret,
	) {
	}

	/**
	 * @param array{
	 *     textBody: string,
	 *     htmlBody: ?string,
	 *     headers: array<string, string>,
	 *     attachments: list<array{filename: string, contentType: string, bodyBase64: string, disposition?: string, contentId?: ?string}>
	 * } $payload
	 */
	public function encrypt(int $siteId, int $messageId, array $payload): string
	{
		$key = $this->deriveKey();
		$aad = $this->associatedData($siteId, $messageId);
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$plaintext = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

		try {
			$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $key);
		} finally {
			sodium_memzero($key);
			sodium_memzero($plaintext);
		}

		return json_encode([
			'v' => self::ENVELOPE_VERSION,
			'n' => base64_encode($nonce),
			'c' => base64_encode($ciphertext),
		], JSON_THROW_ON_ERROR);
	}

	/**
	 * @return array{
	 *     textBody: string,
	 *     htmlBody: ?string,
	 *     headers: array<string, string>,
	 *     attachments: list<array{filename: string, contentType: string, bodyBase64: string, disposition?: string, contentId?: ?string}>
	 * }
	 */
	public function decrypt(int $siteId, int $messageId, string $envelopeJson): array
	{
		$envelope = json_decode($envelopeJson, true, 16, JSON_THROW_ON_ERROR);
		if (
			!is_array($envelope) ||
			self::ENVELOPE_VERSION !== ($envelope['v'] ?? null) ||
			!is_string($envelope['n'] ?? null) ||
			!is_string($envelope['c'] ?? null)
		) {
			throw new \UnexpectedValueException('Encrypted email copy envelope is invalid.');
		}

		$nonce = base64_decode($envelope['n'], true);
		$ciphertext = base64_decode($envelope['c'], true);
		if (
			false === $nonce ||
			SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES !== strlen($nonce) ||
			false === $ciphertext ||
			strlen($ciphertext) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES
		) {
			throw new \UnexpectedValueException('Encrypted email copy payload is corrupted.');
		}

		$key = $this->deriveKey();
		$aad = $this->associatedData($siteId, $messageId);
		try {
			$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $key);
			if (false === $plaintext) {
				throw new \UnexpectedValueException('Encrypted email copy failed authentication.');
			}
			try {
				$decoded = json_decode($plaintext, true, 64, JSON_THROW_ON_ERROR);
				if (!is_array($decoded)) {
					throw new \UnexpectedValueException('Decrypted email copy is not a JSON object.');
				}

				/** @var array{textBody: string, htmlBody: ?string, headers: array<string, string>, attachments: list<array{filename: string, contentType: string, bodyBase64: string, disposition?: string, contentId?: ?string}>} $decoded */
				return $decoded;
			} finally {
				sodium_memzero($plaintext);
			}
		} finally {
			sodium_memzero($key);
		}
	}

	private function deriveKey(): string
	{
		if ('' === trim($this->appSecret)) {
			throw new \RuntimeException('APP_SECRET / kernel.secret is required to encrypt or decrypt stored email copies.');
		}

		return hash_hkdf('sha256', $this->appSecret, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'iikiti:comm_message_copy:v1');
	}

	private function associatedData(int $siteId, int $messageId): string
	{
		return sprintf('comm_message:%d:%d', $siteId, $messageId);
	}
}
