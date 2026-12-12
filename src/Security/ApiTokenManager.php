<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\User;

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

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $recorder,
	) {
	}

	/**
	 * @param array<string, int> $authenticationProofs
	 */
	public function getOrCreateToken(User $user, array $authenticationProofs = []): ApiToken
	{
		$existing = $this->entityManager->
			getRepository(ApiToken::class)->
			findOneBy(['user' => $user]);

		if (null !== $existing && !$existing->isExpired() && $existing->isCurrentVersion()) {
			$merged = $existing->getAuthenticationProofs();
			$needsUpgrade = false;
			foreach ($authenticationProofs as $method => $timestamp) {
				if (!isset($merged[$method]) || $timestamp > $merged[$method]) {
					$merged[$method] = $timestamp;
					$needsUpgrade = true;
				}
			}

			if (!$needsUpgrade) {
				return $existing;
			}

			// Rotate the bearer secret when authentication proofs upgrade so prior
			// sessions holding the old token do not silently inherit Sudo Mode.
			$authenticationProofs = $merged;
		}

		$username = $user->getUserIdentifier();

		if (null !== $existing) {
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

		$token = new ApiToken();
		$createdDate = new \DateTimeImmutable();
		$token->setToken(ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32)));
		$token->setSiteId(0);
		$token->setCreatedDate($createdDate);
		$token->setUser($user);
		$token->setExpiresAt($createdDate->modify(sprintf('+%d seconds', self::TOKEN_TTL_SECONDS)));
		if ([] !== $authenticationProofs) {
			$token->setAuthenticationProofs($authenticationProofs);
		}

		$this->entityManager->persist($token);
		$this->entityManager->flush();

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
}
