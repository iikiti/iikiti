<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Field;

use iikiti\CMS\Malware\UploadMalwareScannerInterface;
use iikiti\CMS\Malware\UploadScanContext;
use iikiti\CMS\Malware\UploadScanDecision;

/**
 * Validates and normalizes `signature` form field payloads.
 *
 * Accepts strictly two safe formats:
 * 1. Drawn PNG data URI (`data:image/png;base64,...`, <= 256 KiB, valid PNG magic header, <= 2000x1000).
 * 2. Typed signature (`{ mode: 'typed', text, font, signedAt? }`).
 *
 * Explicitly rejects SVG, HTML, and any non-PNG image formats to prevent XSS and PDF renderer exploits.
 */
final class FormSignatureValidator
{
	public const int MAX_PNG_BYTES = 262_144;
	public const int MAX_WIDTH = 2000;
	public const int MAX_HEIGHT = 1000;
	public const int MAX_TYPED_LENGTH = 120;

	/** @var list<string> */
	public const array ALLOWED_FONTS = ['serif', 'script', 'sans'];

	private const string PNG_MAGIC = "\x89PNG\r\n\x1a\n";
	private const string PNG_DATA_URI_PREFIX = 'data:image/png;base64,';

	/**
	 * @return array{value: array<string, mixed>|null, error: string|null}
	 */
	public static function validate(mixed $raw, bool $required = false, ?UploadMalwareScannerInterface $scanner = null): array
	{
		if (null === $raw || '' === $raw || (is_array($raw) && [] === $raw)) {
			return [
				'value' => null,
				'error' => $required ? 'Signature is required.' : null,
			];
		}

		// Accept JSON-encoded typed signatures sent via hidden form input.
		if (is_string($raw)) {
			$trimmed = trim($raw);
			if ('' === $trimmed) {
				return [
					'value' => null,
					'error' => $required ? 'Signature is required.' : null,
				];
			}
			if (str_starts_with($trimmed, '{')) {
				try {
					$decoded = json_decode($trimmed, true, 8, JSON_THROW_ON_ERROR);
				} catch (\JsonException) {
					return ['value' => null, 'error' => 'Invalid signature payload.'];
				}
				if (!is_array($decoded)) {
					return ['value' => null, 'error' => 'Invalid signature payload.'];
				}

				return self::validateTyped($decoded, $required);
			}

			return self::validateDrawnDataUri($trimmed, $scanner);
		}

		if (is_array($raw)) {
			$mode = is_string($raw['mode'] ?? null) ? strtolower(trim($raw['mode'])) : '';
			if ('drawn' === $mode && is_string($raw['dataUri'] ?? null)) {
				return self::validateDrawnDataUri(trim($raw['dataUri']), $scanner);
			}
			if ('typed' === $mode || isset($raw['text'])) {
				return self::validateTyped($raw, $required);
			}

			return ['value' => null, 'error' => 'Unsupported signature format.'];
		}

		return ['value' => null, 'error' => 'Invalid signature value.'];
	}

	/**
	 * Decodes raw PNG bytes from a previously validated drawn signature payload.
	 *
	 * @param array<string, mixed> $signature
	 */
	public static function decodeValidatedPngBytes(array $signature): ?string
	{
		if (($signature['mode'] ?? null) !== 'drawn' || !is_string($signature['dataUri'] ?? null)) {
			return null;
		}
		$dataUri = $signature['dataUri'];
		if (!str_starts_with($dataUri, self::PNG_DATA_URI_PREFIX)) {
			return null;
		}
		$b64 = substr($dataUri, strlen(self::PNG_DATA_URI_PREFIX));
		$bytes = base64_decode($b64, true);
		if (false === $bytes || '' === $bytes || strlen($bytes) > self::MAX_PNG_BYTES) {
			return null;
		}
		if (!str_starts_with($bytes, self::PNG_MAGIC)) {
			return null;
		}

		return $bytes;
	}

	/**
	 * @return array{value: array<string, mixed>|null, error: string|null}
	 */
	private static function validateDrawnDataUri(string $dataUri, ?UploadMalwareScannerInterface $scanner = null): array
	{
		if (!str_starts_with($dataUri, self::PNG_DATA_URI_PREFIX)) {
			return ['value' => null, 'error' => 'Only PNG drawn signatures or typed signatures are accepted.'];
		}

		$b64 = substr($dataUri, strlen(self::PNG_DATA_URI_PREFIX));
		if ('' === $b64 || 1 !== preg_match('/^[A-Za-z0-9+\/=]+$/', $b64)) {
			return ['value' => null, 'error' => 'Signature image data is invalid.'];
		}

		// Fast upper-bound check before allocating decoded bytes.
		if (strlen($b64) > (int) ceil(self::MAX_PNG_BYTES * 4 / 3) + 4) {
			return ['value' => null, 'error' => 'Signature image exceeds the maximum allowed size (256 KiB).'];
		}

		$bytes = base64_decode($b64, true);
		if (false === $bytes || '' === $bytes) {
			return ['value' => null, 'error' => 'Signature image base64 encoding is invalid.'];
		}
		if (strlen($bytes) > self::MAX_PNG_BYTES) {
			return ['value' => null, 'error' => 'Signature image exceeds the maximum allowed size (256 KiB).'];
		}
		if (!str_starts_with($bytes, self::PNG_MAGIC)) {
			return ['value' => null, 'error' => 'Signature image must be a valid PNG file.'];
		}

		if (null !== $scanner && $scanner->isActive()) {
			$verdict = $scanner->scanBytes(
				$bytes,
				new UploadScanContext('form_attachment', 'signature', originalFilename: 'signature.png', mimeType: 'image/png', sizeBytes: strlen($bytes), timeoutSeconds: 4),
			);
			if (UploadScanDecision::INFECTED === $verdict->decision) {
				return ['value' => null, 'error' => 'Signature image was rejected by security scanning.'];
			}
			if (UploadScanDecision::UNAVAILABLE === $verdict->decision) {
				return ['value' => null, 'error' => 'Security scanner is temporarily unavailable. Please try again.'];
			}
		}

		$info = @getimagesizefromstring($bytes);
		if (false === $info || 'image/png' !== $info['mime']) {
			return ['value' => null, 'error' => 'Signature image could not be verified as PNG.'];
		}
		$width = $info[0];
		$height = $info[1];
		if ($width < 1 || $height < 1 || $width > self::MAX_WIDTH || $height > self::MAX_HEIGHT) {
			return ['value' => null, 'error' => sprintf('Signature dimensions must not exceed %dx%d pixels.', self::MAX_WIDTH, self::MAX_HEIGHT)];
		}

		// Re-encode through GD when available to reject malformed IDAT streams and strip polyglot/ancillary chunks.
		if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
			$img = @imagecreatefromstring($bytes);
			if (false === $img) {
				return ['value' => null, 'error' => 'Signature image stream is corrupted.'];
			}
			imagesavealpha($img, true);
			ob_start();
			$encoded = imagepng($img, null, 6);
			$cleanBytes = ob_get_clean();
			if (!$encoded || !is_string($cleanBytes) || '' === $cleanBytes || strlen($cleanBytes) > self::MAX_PNG_BYTES) {
				return ['value' => null, 'error' => 'Signature image could not be normalized.'];
			}
			$bytes = $cleanBytes;
		}

		return [
			'value' => [
				'mode' => 'drawn',
				'mime' => 'image/png',
				'width' => $width,
				'height' => $height,
				'dataUri' => self::PNG_DATA_URI_PREFIX.base64_encode($bytes),
			],
			'error' => null,
		];
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return array{value: array<string, mixed>|null, error: string|null}
	 */
	private static function validateTyped(array $data, bool $required): array
	{
		$rawText = $data['text'] ?? '';
		if (!is_string($rawText)) {
			return ['value' => null, 'error' => 'Typed signature text must be a string.'];
		}
		// Strip ASCII control characters to prevent rendering quirks in PDFs.
		$clean = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $rawText));
		if ('' === $clean) {
			return [
				'value' => null,
				'error' => $required ? 'Signature is required.' : null,
			];
		}
		if (mb_strlen($clean) > self::MAX_TYPED_LENGTH) {
			return ['value' => null, 'error' => sprintf('Typed signature must be at most %d characters.', self::MAX_TYPED_LENGTH)];
		}

		$rawFont = is_string($data['font'] ?? null) ? strtolower(trim($data['font'])) : 'script';
		$font = in_array($rawFont, self::ALLOWED_FONTS, true) ? $rawFont : 'script';

		$result = [
			'mode' => 'typed',
			'text' => $clean,
			'font' => $font,
		];

		$signedAt = $data['signedAt'] ?? null;
		if (is_string($signedAt) && '' !== trim($signedAt)) {
			try {
				$dt = new \DateTimeImmutable(trim($signedAt));
				$result['signedAt'] = $dt->format(\DateTimeInterface::ATOM);
			} catch (\Exception) {
				// Ignore malformed client timestamp; server stamps authoritative submission time.
			}
		}

		return ['value' => $result, 'error' => null];
	}
}
