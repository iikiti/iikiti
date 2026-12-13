<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Manages ephemeral API tokens for authenticated users accessing admin endpoints.
 *
 * When a user loads the admin UI, the controller calls {@see getOrCreateToken()}
 * to obtain a non-expired API token. The token is short-lived and refreshed
 * on each page load. Expired tokens are cleaned up automatically.
 */
class ApiTokenManager
{
	public const TOKEN_TTL_SECONDS = 3600;
	private const SESSION_KEY = '_iikiti_ephemeral_api_token';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $recorder,
		private readonly ?RequestStack $requestStack = null,
	) {
	}

	/**
	 * @param array<string, int> $authenticationProofs
	 */
	public function getOrCreateToken(User $user, array $authenticationProofs = []): ApiToken
	{
		$repository = $this->entityManager->getRepository(ApiToken::class);
		$sessionRaw = $this->readSessionToken($user);
		$existing = null;

		if (null !== $sessionRaw) {
			$existing = $repository->findOneBy([
				'user' => $user,
				'tokenHash' => hash('sha256', $sessionRaw),
			]);
		}

		if ($existing instanceof ApiToken && !$existing->isExpired() && $existing->isCurrentVersion()) {
			$merged = $existing->getAuthenticationProofs();
			$needsUpgrade = false;
			foreach ($authenticationProofs as $method => $timestamp) {
				if (!isset($merged[$method]) || $timestamp > $merged[$method]) {
					$merged[$method] = $timestamp;
					$needsUpgrade = true;
				}
			}

			if (!$needsUpgrade) {
				$existing->setPlainToken($sessionRaw);

				return $existing;
			}

			// Rotate the bearer secret when authentication proofs upgrade so prior
			// sessions holding the old token do not silently inherit Sudo Mode.
			$authenticationProofs = $merged;
		}

		$username = $user->getUserIdentifier();

		if ($existing instanceof ApiToken) {
			$this->entityManager->remove($existing);
			$this->entityManager->flush();
			$this->recorder->record(
				sprintf('Deleted outdated API token for %s', $username),
				'deleted_api_token',
				'ApiToken',
				$existing->getId(),
				null,
				null,
				['userId' => $user->getId()],
			);
		}

		$this->pruneExpiredForUser($repository, $user);

		$rawToken = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$createdDate = new \DateTimeImmutable();
		$token->setToken($rawToken);
		$token->setSiteId(0);
		$token->setCreatedDate($createdDate);
		$token->setUser($user);
		$token->setExpiresAt($createdDate->modify(sprintf('+%d seconds', self::TOKEN_TTL_SECONDS)));
		if ([] !== $authenticationProofs) {
			$token->setAuthenticationProofs($authenticationProofs);
		}

		$this->entityManager->persist($token);
		$this->entityManager->flush();
		$this->writeSessionToken($user, $rawToken);

		$this->recorder->record(
			sprintf('Created API token for %s', $username),
			'created_api_token',
			'ApiToken',
			$token->getId(),
			null,
			null,
			['userId' => $user->getId(), 'expiresAt' => $token->getExpiresAt()?->format(\DATE_ATOM)],
		);

		return $token;
	}

	/**
	 * Revokes all ephemeral session/admin API tokens belonging to the given user
	 * (e.g. on logout or deactivation) so separate consumer runtimes cannot reuse cached tokens.
	 */
	public function revokeForUser(User $user, string $reason = 'logout'): void
	{
		$this->clearSessionToken();

		/** @var \iikiti\CMS\Repository\Object\ApiTokenRepository $repository */
		$repository = $this->entityManager->getRepository(ApiToken::class);
		/** @var list<ApiToken> $tokens */
		$tokens = $repository->findBy(['user' => $user], options: ['cache' => false]);
		if ([] === $tokens) {
			return;
		}

		$tokenIds = [];
		foreach ($tokens as $token) {
			$tokenIds[] = $token->getId();
			$this->entityManager->remove($token);
		}
		$this->entityManager->flush();

		$username = $user->getUserIdentifier();
		$details = ['userId' => $user->getId()];
		if ('logout' !== $reason) {
			$details['reason'] = $reason;
		}
		foreach ($tokenIds as $tokenId) {
			$this->recorder->record(
				sprintf('Revoked API token (%s) for %s', $reason, $username),
				'deleted_api_token',
				'ApiToken',
				$tokenId,
				null,
				null,
				$details,
			);
		}
	}

	/**
	 * @param \Doctrine\Persistence\ObjectRepository<ApiToken> $repository
	 */
	private function pruneExpiredForUser(\Doctrine\Persistence\ObjectRepository $repository, User $user): void
	{
		/** @var list<ApiToken> $tokens */
		$tokens = $repository->findBy(['user' => $user]);
		$removed = false;
		foreach ($tokens as $candidate) {
			if ($candidate->isExpired()) {
				$this->entityManager->remove($candidate);
				$removed = true;
			}
		}
		if ($removed) {
			$this->entityManager->flush();
		}
	}

	private function readSessionToken(User $user): ?string
	{
		$request = $this->requestStack?->getCurrentRequest();
		if (null === $request || !$request->hasSession()) {
			return null;
		}
		$session = $request->getSession();
		$stored = $session->get(self::SESSION_KEY);
		if (!is_array($stored)) {
			return null;
		}
		$userId = (int) ($user->getId() ?? 0);
		if ($userId <= 0 || ($stored['userId'] ?? null) !== $userId || !is_string($stored['token'] ?? null)) {
			return null;
		}

		return $stored['token'];
	}

	private function writeSessionToken(User $user, string $rawToken): void
	{
		$request = $this->requestStack?->getCurrentRequest();
		if (null === $request || !$request->hasSession()) {
			return;
		}
		$userId = (int) ($user->getId() ?? 0);
		if ($userId <= 0) {
			return;
		}
		$request->getSession()->set(self::SESSION_KEY, [
			'userId' => $userId,
			'token' => $rawToken,
		]);
	}

	private function clearSessionToken(): void
	{
		$request = $this->requestStack?->getCurrentRequest();
		if (null === $request || !$request->hasSession()) {
			return;
		}
		$request->getSession()->remove(self::SESSION_KEY);
	}
}
