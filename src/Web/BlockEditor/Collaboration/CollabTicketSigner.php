<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signs and verifies short-lived HMAC-SHA256 collaboration room tickets using
 * a dedicated HKDF-derived subkey (`iikiti.collab.ticket.v1`), so the raw
 * application secret is never reused directly across domains.
 */
final class CollabTicketSigner
{
	private const HKDF_INFO = 'iikiti.collab.ticket.v1';
	private const DEFAULT_TTL_SECONDS = 60;

	private readonly string $signingKey;

	public function __construct(
		#[Autowire('%env(string:APP_SECRET)%')]
		string $appSecret,
		#[Autowire('%env(default::string:COLLAB_TICKET_SECRET)%')]
		?string $collabSecret = null,
	) {
		$ikm = (is_string($collabSecret) && '' !== $collabSecret) ? $collabSecret : $appSecret;
		$this->signingKey = hash_hkdf('sha256', $ikm, 32, self::HKDF_INFO, '');
	}

	/**
	 * @return array{ticket: string, expiresAt: int}
	 */
	public function issue(
		string $room,
		int $siteId,
		int|string $userId,
		string $displayName,
		string $color,
		int $epoch,
		?int $ttlSeconds = null,
		string $mode = 'collaborative',
	): array {
		$now = time();
		$exp = $now + ($ttlSeconds ?? self::DEFAULT_TTL_SECONDS);
		$payload = [
			'jti' => bin2hex(random_bytes(16)),
			'room' => $room,
			'siteId' => $siteId,
			'userId' => (string) $userId,
			'displayName' => $displayName,
			'color' => $color,
			'epoch' => $epoch,
			'mode' => $mode,
			'iat' => $now,
			'exp' => $exp,
		];

		$encoded = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
		$sig = self::base64UrlEncode(hash_hmac('sha256', $encoded, $this->signingKey, true));

		return [
			'ticket' => $encoded.'.'.$sig,
			'expiresAt' => $exp,
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function verify(string $ticket, ?int $now = null): ?array
	{
		$parts = explode('.', $ticket);
		if (2 !== count($parts) || '' === $parts[0] || '' === $parts[1]) {
			return null;
		}

		$expectedSig = self::base64UrlEncode(hash_hmac('sha256', $parts[0], $this->signingKey, true));
		if (!hash_equals($expectedSig, $parts[1])) {
			return null;
		}

		$decodedJson = self::base64UrlDecode($parts[0]);
		if (null === $decodedJson) {
			return null;
		}

		try {
			$claims = json_decode($decodedJson, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		if (!is_array($claims) || !is_string($claims['jti'] ?? null) || !is_string($claims['room'] ?? null)) {
			return null;
		}

		$exp = $claims['exp'] ?? null;
		if (!is_int($exp) || $exp < ($now ?? time())) {
			return null;
		}

		return $claims;
	}

	private static function base64UrlEncode(string $data): string
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	private static function base64UrlDecode(string $data): ?string
	{
		$padded = strtr($data, '-_', '+/');
		$remainder = strlen($padded) % 4;
		if (0 !== $remainder) {
			$padded .= str_repeat('=', 4 - $remainder);
		}
		$decoded = base64_decode($padded, true);

		return false === $decoded ? null : $decoded;
	}
}
