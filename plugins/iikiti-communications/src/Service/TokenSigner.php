<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * HMAC-SHA256 purpose-bound signed token generator and verifier.
 */
final readonly class TokenSigner
{
	public function __construct(
		#[Autowire('%kernel.secret%')]
		#[\SensitiveParameter]
		private string $appSecret,
	) {
	}

	/**
	 * @param array<string, mixed> $claims
	 */
	public function sign(string $purpose, array $claims, int $ttlSeconds, ?int $now = null): string
	{
		$ts = $now ?? time();
		$payload = [
			'p' => $purpose,
			'iat' => $ts,
			'exp' => $ts + $ttlSeconds,
		] + $claims;
		$encoded = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
		$sig = self::base64UrlEncode(hash_hmac('sha256', $encoded, $this->subkey($purpose), true));

		return $encoded.'.'.$sig;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function verify(string $purpose, string $token, ?int $now = null): ?array
	{
		$parts = explode('.', $token);
		if (2 !== count($parts) || '' === $parts[0] || '' === $parts[1]) {
			return null;
		}

		[$encoded, $sig] = $parts;
		$expectedSig = self::base64UrlEncode(hash_hmac('sha256', $encoded, $this->subkey($purpose), true));
		if (!hash_equals($expectedSig, $sig)) {
			return null;
		}

		$raw = self::base64UrlDecode($encoded);
		if (null === $raw) {
			return null;
		}

		try {
			$decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		if (!is_array($decoded) || ($decoded['p'] ?? null) !== $purpose) {
			return null;
		}

		$exp = $decoded['exp'] ?? null;
		$ts = $now ?? time();
		if (!is_int($exp) || $exp < $ts) {
			return null;
		}

		return $decoded;
	}

	private function subkey(string $purpose): string
	{
		return hash_hmac('sha256', 'communications.token.'.$purpose.'.v1', $this->appSecret, true);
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
