<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Secrets\SecretsApi;
use Symfony\Component\Lock\LockFactory;

/**
 * Manages encrypted OAuth access/refresh tokens on ConnectedAccount DbObjects
 * via SecretsApi, with distributed lock protection around token refresh.
 */
final readonly class ConnectedAccountTokenManager
{
	public function __construct(
		private SecretsApi $secretsApi,
		private EntityManagerInterface $entityManager,
		private ConnectedAccountProviderRegistry $providers,
		private LockFactory $lockFactory,
	) {
	}

	public function storeTokens(ConnectedAccount $account, ConnectedAccountTokenSet $tokens): void
	{
		$this->secretsApi->set($account, ConnectedAccount::SECRET_ACCESS_TOKEN, $tokens->accessToken);
		if (null !== $tokens->refreshToken && '' !== $tokens->refreshToken) {
			$this->secretsApi->set($account, ConnectedAccount::SECRET_REFRESH_TOKEN, $tokens->refreshToken);
		}
		$account->setTokenExpiresAt($tokens->expiresAt);
		$account->setStatus(ConnectedAccount::STATUS_CONNECTED);
		if ([] !== $tokens->scopes) {
			$account->setScopes($tokens->scopes);
		}
		if ([] !== $tokens->metadata) {
			$account->setMetadata(array_merge($account->getMetadata(), $tokens->metadata));
		}
		$this->entityManager->flush();
	}

	public function storeApiKey(ConnectedAccount $account, string $apiKey, bool $preserveManualStatus = false): void
	{
		$this->secretsApi->set($account, ConnectedAccount::SECRET_API_KEY, $apiKey);
		if (!$preserveManualStatus) {
			$account->setStatus(ConnectedAccount::STATUS_CONNECTED);
		}
		$this->entityManager->flush();
	}

	public function getApiKey(ConnectedAccount $account): ?string
	{
		$val = $this->secretsApi->get($account, ConnectedAccount::SECRET_API_KEY);

		return is_string($val) && '' !== $val ? $val : null;
	}

	/**
	 * Returns a valid access token, transparently refreshing if expired.
	 *
	 * @param array<string,string> $oauthClientConfig
	 */
	public function getValidAccessToken(ConnectedAccount $account, array $oauthClientConfig = []): string
	{
		$current = $this->secretsApi->get($account, ConnectedAccount::SECRET_ACCESS_TOKEN);
		if (is_string($current) && '' !== $current && !$account->isTokenExpired()) {
			return $current;
		}

		$lock = $this->lockFactory->createLock('connected_account_refresh_'.(string) $account->getId(), 30.0);
		$lock->acquire(true);
		try {
			$this->entityManager->refresh($account);
			$refreshed = $this->secretsApi->get($account, ConnectedAccount::SECRET_ACCESS_TOKEN);
			if (is_string($refreshed) && '' !== $refreshed && !$account->isTokenExpired()) {
				return $refreshed;
			}

			$refreshToken = $this->secretsApi->get($account, ConnectedAccount::SECRET_REFRESH_TOKEN);
			if (!is_string($refreshToken) || '' === $refreshToken) {
				$account->setStatus(ConnectedAccount::STATUS_EXPIRED);
				$this->entityManager->flush();
				throw new \RuntimeException('Connected account access token expired and no refresh token is available.');
			}

			$provider = $this->providers->get($account->getProvider());
			$newTokens = $provider->refreshAccessToken($refreshToken, $oauthClientConfig);
			$this->storeTokens($account, $newTokens);

			return $newTokens->accessToken;
		} catch (\Throwable $exception) {
			if (ConnectedAccount::STATUS_EXPIRED !== $account->getStatus()) {
				$account->setStatus(ConnectedAccount::STATUS_ERROR);
			}
			$account->setMetadata(array_merge($account->getMetadata(), ['lastError' => ConnectorErrorSanitizer::sanitize($exception->getMessage(), 'Token refresh failed.')]));
			$this->entityManager->flush();
			throw $exception;
		} finally {
			$lock->release();
		}
	}
}
