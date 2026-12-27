<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup;

/**
 * Asymmetric, streaming encryption & Ed25519 manifest signing for backups.
 *
 * - Production holds only `BACKUP_PUBLIC_KEY` (X25519) so a compromised prod
 *   server cannot decrypt historical backups.
 * - Each artifact uses a fresh random 32-byte data key sealed via
 *   `sodium_crypto_box_seal` and streamed via `secretstream_xchacha20poly1305`
 *   in 64 KiB chunks (bounded memory).
 * - Blob IDs are keyed HMAC-SHA256 values so object names never leak plaintext hashes.
 * - Restore/deep-verify must check plaintext SHA-256 against the signed manifest/index.
 */
final class BackupCrypto
{
	public const CHUNK_BYTES = 65_536;
	private const MAGIC = 'IIBK0001';

	/**
	 * Generates fresh X25519 (seal/unseal) and Ed25519 (sign/verify) keypairs
	 * plus a 32-byte HMAC index key (base64-encoded).
	 *
	 * @return array{encryptionPublic: string, encryptionPrivate: string, signingPublic: string, signingPrivate: string, indexKey: string}
	 */
	public static function generateKeys(): array
	{
		$boxKp = sodium_crypto_box_keypair();
		$signKp = sodium_crypto_sign_keypair();

		return [
			'encryptionPublic' => base64_encode(sodium_crypto_box_publickey($boxKp)),
			'encryptionPrivate' => base64_encode(sodium_crypto_box_secretkey($boxKp)),
			'signingPublic' => base64_encode(sodium_crypto_sign_publickey($signKp)),
			'signingPrivate' => base64_encode(sodium_crypto_sign_secretkey($signKp)),
			'indexKey' => base64_encode(random_bytes(32)),
		];
	}

	public static function blobId(string $plaintextSha256, string $indexKeyBase64): string
	{
		$key = self::decodeKey($indexKeyBase64, 32, 'BACKUP_INDEX_KEY');

		return hash_hmac('sha256', strtolower($plaintextSha256), $key);
	}

	/**
	 * Encrypts `$input` stream to `$output` stream using a fresh sealed data key
	 * and chunked secretstream. Returns plaintext SHA-256, ciphertext SHA-256, and byte counts.
	 *
	 * @param resource $input
	 * @param resource $output
	 *
	 * @return array{plaintextBytes: int, plaintextSha256: string, ciphertextBytes: int, ciphertextSha256: string}
	 */
	public static function encryptStream($input, $output, string $recipientPublicKeyBase64): array
	{
		$recipientPub = self::decodeKey($recipientPublicKeyBase64, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'BACKUP_PUBLIC_KEY');
		$dataKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
		$sealedKey = sodium_crypto_box_seal($dataKey, $recipientPub);

		[$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($dataKey);
		sodium_memzero($dataKey);

		$plainHash = hash_init('sha256');
		$cipherHash = hash_init('sha256');
		$plainBytes = 0;
		$cipherBytes = 0;

		$prefix = self::MAGIC.pack('N', strlen($sealedKey)).$sealedKey.$header;
		fwrite($output, $prefix);
		hash_update($cipherHash, $prefix);
		$cipherBytes += strlen($prefix);

		$chunkIndex = 0;
		while (!feof($input)) {
			$chunk = fread($input, self::CHUNK_BYTES);
			if (false === $chunk) {
				throw new \RuntimeException('Failed reading backup input stream.');
			}
			$isFinal = feof($input);
			if ('' === $chunk && !$isFinal) {
				continue;
			}
			$plainBytes += strlen($chunk);
			hash_update($plainHash, $chunk);

			$ad = 0 === $chunkIndex ? $prefix : '';
			$tag = $isFinal ?
				SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL :
				SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
			$encrypted = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, $ad, $tag);
			$frame = pack('N', strlen($encrypted)).$encrypted;
			++$chunkIndex;

			fwrite($output, $frame);
			hash_update($cipherHash, $frame);
			$cipherBytes += strlen($frame);
		}

		return [
			'plaintextBytes' => $plainBytes,
			'plaintextSha256' => hash_final($plainHash),
			'ciphertextBytes' => $cipherBytes,
			'ciphertextSha256' => hash_final($cipherHash),
		];
	}

	/**
	 * Decrypts `$input` stream to `$output` stream and optionally verifies the
	 * resulting plaintext SHA-256 (fail closed on mismatch).
	 *
	 * @param resource $input
	 * @param resource $output
	 *
	 * @return array{plaintextBytes: int, plaintextSha256: string}
	 */
	public static function decryptStream(
		$input,
		$output,
		string $recipientPublicKeyBase64,
		#[\SensitiveParameter]
		string $recipientPrivateKeyBase64,
		?string $expectedPlaintextSha256 = null,
	): array {
		$pub = self::decodeKey($recipientPublicKeyBase64, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'BACKUP_PUBLIC_KEY');
		$priv = self::decodeKey($recipientPrivateKeyBase64, SODIUM_CRYPTO_BOX_SECRETKEYBYTES, 'BACKUP_PRIVATE_KEY');
		try {
			$keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($priv, $pub);
		} finally {
			sodium_memzero($priv);
		}

		$magic = self::readExact($input, strlen(self::MAGIC));
		if (self::MAGIC !== $magic) {
			sodium_memzero($keypair);
			throw new \RuntimeException('Invalid encrypted backup artifact header.');
		}
		$sealedLenBin = self::readExact($input, 4);
		$unpacked = unpack('Nlen', $sealedLenBin);
		$sealedLen = is_array($unpacked) ? (int) $unpacked['len'] : 0;
		if ($sealedLen <= 0 || $sealedLen > 1024) {
			sodium_memzero($keypair);
			throw new \RuntimeException('Invalid sealed data key length.');
		}
		$sealedKey = self::readExact($input, $sealedLen);
		$header = self::readExact($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
		$prefix = $magic.$sealedLenBin.$sealedKey.$header;

		$dataKey = sodium_crypto_box_seal_open($sealedKey, $keypair);
		sodium_memzero($keypair);
		if (false === $dataKey) {
			throw new \RuntimeException('Unable to unseal backup data key.');
		}

		$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $dataKey);
		sodium_memzero($dataKey);

		$plainHash = hash_init('sha256');
		$plainBytes = 0;
		$sawFinal = false;
		$chunkIndex = 0;

		while (!feof($input)) {
			$frameLenBin = fread($input, 4);
			if (false === $frameLenBin || '' === $frameLenBin) {
				break;
			}
			if (4 !== strlen($frameLenBin)) {
				throw new \RuntimeException('Truncated encrypted frame length.');
			}
			$frameUnpacked = unpack('Nlen', $frameLenBin);
			$frameLen = is_array($frameUnpacked) ? (int) $frameUnpacked['len'] : 0;
			if ($frameLen <= 0 || $frameLen > (self::CHUNK_BYTES + 1024)) {
				throw new \RuntimeException('Invalid encrypted frame length.');
			}
			$cipherChunk = self::readExact($input, $frameLen);
			$ad = 0 === $chunkIndex ? $prefix : '';
			$pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipherChunk, $ad);
			if (false === $pulled) {
				throw new \RuntimeException('Backup ciphertext authentication failed.');
			}
			[$plainChunk, $tag] = $pulled;
			++$chunkIndex;
			fwrite($output, $plainChunk);
			hash_update($plainHash, $plainChunk);
			$plainBytes += strlen($plainChunk);

			if (SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $tag) {
				$sawFinal = true;
				break;
			}
		}

		if (!$sawFinal) {
			throw new \RuntimeException('Backup stream ended unexpectedly before final authenticated tag.');
		}

		// Reject any trailing unauthenticated bytes after TAG_FINAL.
		$trailing = fread($input, 1);
		if (false !== $trailing && '' !== $trailing) {
			throw new \RuntimeException('Unexpected trailing bytes after authenticated backup stream.');
		}

		$actualSha = hash_final($plainHash);
		if (null !== $expectedPlaintextSha256 && !hash_equals(strtolower($expectedPlaintextSha256), $actualSha)) {
			throw new \RuntimeException(sprintf('Plaintext SHA-256 mismatch (expected %s, got %s).', $expectedPlaintextSha256, $actualSha));
		}

		return ['plaintextBytes' => $plainBytes, 'plaintextSha256' => $actualSha];
	}

	/** @param array<string, mixed> $manifest */
	public static function signManifest(
		array $manifest,
		#[\SensitiveParameter]
		string $signingPrivateKeyBase64,
		string $domain = 'iikiti-backup-manifest-v1:',
	): string {
		$priv = self::decodeKey($signingPrivateKeyBase64, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'BACKUP_SIGNING_KEY');
		$payload = $domain.self::canonicalManifestBytes($manifest);
		try {
			return base64_encode(sodium_crypto_sign_detached($payload, $priv));
		} finally {
			sodium_memzero($priv);
		}
	}

	/** @param array<string, mixed> $manifest */
	public static function verifyManifest(
		array $manifest,
		string $signatureBase64,
		string $signingPublicKeyBase64,
		string $domain = 'iikiti-backup-manifest-v1:',
	): bool {
		$pub = self::decodeKey($signingPublicKeyBase64, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'BACKUP_SIGNING_PUBLIC_KEY');
		$sig = base64_decode($signatureBase64, true);
		if (false === $sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen($sig)) {
			return false;
		}
		$payload = $domain.self::canonicalManifestBytes($manifest);

		return sodium_crypto_sign_verify_detached($sig, $payload, $pub);
	}

	/** @param array<string, mixed> $manifest */
	private static function canonicalManifestBytes(array $manifest): string
	{
		unset($manifest['signature']);
		$canonical = \iikiti\CMS\Transfer\Config\CanonicalSerializer::canonicalize($manifest);

		return json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	/** @param resource $stream
	 * @param int<1, max> $length
	 */
	private static function readExact($stream, int $length): string
	{
		$buffer = '';
		while (($remaining = $length - strlen($buffer)) > 0) {
			$chunk = fread($stream, $remaining);
			if (false === $chunk || '' === $chunk) {
				throw new \RuntimeException('Unexpected end of encrypted backup stream.');
			}
			$buffer .= $chunk;
		}

		return $buffer;
	}

	/** @return non-empty-string */
	private static function decodeKey(string $base64, int $expectedBytes, string $name): string
	{
		$raw = base64_decode(trim($base64), true);
		if (false === $raw || '' === $raw || strlen($raw) !== $expectedBytes) {
			throw new \InvalidArgumentException(sprintf('Key "%s" must be base64-encoded %d bytes.', $name, $expectedBytes));
		}

		return $raw;
	}
}
