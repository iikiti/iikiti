<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Service;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Stores single-use, short-TTL WebAuthn ceremony challenges in the session
 * bound to purpose (`register`, `mfa`, `login`), RP ID, and optional user ID.
 */
final class WebauthnChallengeStore
{
	public const string PURPOSE_REGISTER = 'register';
	public const string PURPOSE_MFA = 'mfa';
	public const string PURPOSE_LOGIN = 'login';

	private const int TTL_SECONDS = 300;
	private const string SESSION_PREFIX = '_iikiti_webauthn_challenge_';

	public function __construct(
		private readonly RequestStack $requestStack,
	) {
	}

	/**
	 * Generates and stores a new 32-byte random challenge.
	 *
	 * @return string Raw binary challenge bytes
	 */
	public function issue(string $purpose, string $rpId, ?int $userId = null, ?string $userHandle = null): string
	{
		$challenge = random_bytes(32);
		$session = $this->requestStack->getSession();
		$session->set(self::SESSION_PREFIX.$purpose, [
			'challenge' => base64_encode($challenge),
			'rp_id' => $rpId,
			'user_id' => $userId,
			'user_handle' => $userHandle,
			'expires_at' => time() + self::TTL_SECONDS,
		]);

		return $challenge;
	}

	/**
	 * Atomically consumes and returns the stored challenge if valid and unexpired.
	 *
	 * @return array{challenge: string, rpId: string, userId: ?int, userHandle: ?string}|null
	 */
	public function consume(string $purpose, string $expectedRpId, ?int $expectedUserId = null): ?array
	{
		$session = $this->requestStack->getSession();
		$key = self::SESSION_PREFIX.$purpose;
		$stored = $session->get($key);
		$session->remove($key);

		if (!\is_array($stored)) {
			return null;
		}

		$encoded = $stored['challenge'] ?? null;
		$rpId = $stored['rp_id'] ?? null;
		$userId = $stored['user_id'] ?? null;
		$userHandle = $stored['user_handle'] ?? null;
		$expiresAt = $stored['expires_at'] ?? null;

		if (!\is_string($encoded) || !\is_string($rpId) || !\is_int($expiresAt) || $expiresAt < time()) {
			return null;
		}
		if ($rpId !== $expectedRpId) {
			return null;
		}
		if (null !== $expectedUserId && $userId !== $expectedUserId) {
			return null;
		}

		$raw = base64_decode($encoded, true);
		if (false === $raw || '' === $raw) {
			return null;
		}

		return [
			'challenge' => $raw,
			'rpId' => $rpId,
			'userId' => \is_int($userId) ? $userId : null,
			'userHandle' => \is_string($userHandle) && '' !== $userHandle ? $userHandle : null,
		];
	}
}
