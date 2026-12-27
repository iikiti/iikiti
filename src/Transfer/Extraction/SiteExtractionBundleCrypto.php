<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Extraction;

use iikiti\CMS\Backup\BackupCrypto;

/**
 * Signed, sealed-box encrypted bundle codec for standalone site extraction.
 * Uses a dedicated `INSTANCE_SIGNING_KEY` (Ed25519), strictly separate from
 * `BACKUP_SIGNING_KEY` under the one-key-per-purpose rule.
 */
final class SiteExtractionBundleCrypto
{
	/**
	 * Encrypts a JSON manifest to `$recipientPublicKey` and signs its envelope
	 * metadata with the source instance's dedicated `INSTANCE_SIGNING_KEY`.
	 *
	 * @param array<string, mixed> $bundlePayload
	 *
	 * @return array{envelope: array<string, mixed>, ciphertext: string}
	 */
	public static function sealAndSign(
		array $bundlePayload,
		string $recipientPublicKeyBase64,
		#[\SensitiveParameter]
		string $instanceSigningPrivateKeyBase64,
	): array {
		$in = fopen('php://temp', 'r+b');
		$out = fopen('php://temp', 'r+b');
		if (false === $in || false === $out) {
			throw new \RuntimeException('Unable to allocate temporary memory stream.');
		}
		try {
			$json = json_encode($bundlePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			fwrite($in, $json);
			rewind($in);

			$meta = BackupCrypto::encryptStream($in, $out, $recipientPublicKeyBase64);
			rewind($out);
			$ciphertext = stream_get_contents($out);
			if (false === $ciphertext) {
				throw new \RuntimeException('Failed reading sealed extraction bundle.');
			}
		} finally {
			fclose($in);
			fclose($out);
		}

		$envelope = [
			'format' => 'iikiti-site-extract-v1',
			'plaintextBytes' => $meta['plaintextBytes'],
			'plaintextSha256' => $meta['plaintextSha256'],
			'ciphertextSha256' => $meta['ciphertextSha256'],
			'createdAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
		];
		$envelope['signature'] = BackupCrypto::signManifest($envelope, $instanceSigningPrivateKeyBase64, 'iikiti-site-extract-v1:');

		return ['envelope' => $envelope, 'ciphertext' => $ciphertext];
	}

	/**
	 * Verifies source Ed25519 signature + plaintext SHA-256 and decrypts bundle.
	 * Fails closed on any signature, ciphertext, or hash mismatch.
	 *
	 * @param array<string, mixed> $envelope
	 *
	 * @return array<string, mixed>
	 */
	public static function verifyAndOpen(
		array $envelope,
		string $ciphertext,
		string $sourceSigningPublicKeyBase64,
		string $recipientPublicKeyBase64,
		#[\SensitiveParameter]
		string $recipientPrivateKeyBase64,
	): array {
		if ('iikiti-site-extract-v1' !== ($envelope['format'] ?? null)) {
			throw new \RuntimeException('Unsupported or missing extraction bundle format.');
		}
		$signature = $envelope['signature'] ?? null;
		if (!is_string($signature) || !BackupCrypto::verifyManifest($envelope, $signature, $sourceSigningPublicKeyBase64, 'iikiti-site-extract-v1:')) {
			throw new \RuntimeException('Extraction bundle signature verification failed.');
		}
		$expectedCipherSha = $envelope['ciphertextSha256'] ?? null;
		if (!is_string($expectedCipherSha) || 1 !== preg_match('/^[a-f0-9]{64}$/i', $expectedCipherSha) || !hash_equals(strtolower($expectedCipherSha), hash('sha256', $ciphertext))) {
			throw new \RuntimeException('Extraction bundle ciphertext SHA-256 mismatch.');
		}
		$expectedPlainSha = $envelope['plaintextSha256'] ?? null;
		if (!is_string($expectedPlainSha) || 1 !== preg_match('/^[a-f0-9]{64}$/i', $expectedPlainSha)) {
			throw new \RuntimeException('Extraction bundle is missing a valid plaintext SHA-256 digest.');
		}

		$in = fopen('php://temp', 'r+b');
		$out = fopen('php://temp', 'r+b');
		if (false === $in || false === $out) {
			throw new \RuntimeException('Unable to allocate temporary memory stream.');
		}
		try {
			fwrite($in, $ciphertext);
			rewind($in);
			BackupCrypto::decryptStream($in, $out, $recipientPublicKeyBase64, $recipientPrivateKeyBase64, $expectedPlainSha);
			rewind($out);
			$json = stream_get_contents($out);
			if (false === $json) {
				throw new \RuntimeException('Failed reading decrypted extraction bundle.');
			}
			$decoded = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
			if (!is_array($decoded)) {
				throw new \RuntimeException('Decrypted extraction bundle must decode to an object.');
			}

			return $decoded;
		} finally {
			fclose($in);
			fclose($out);
		}
	}
}
