<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;

/**
 * Reusable base class for OAuth 2.0 ConnectedAccount-backed email relay providers
 * (Google Workspace, Microsoft 365).
 *
 * ConnectedAccount is strictly global (SITE_SPECIFIC = false, site_id = 0), so
 * site-scoped transports (site_id > 0) MUST have an explicit ConnectedAccountSiteLink
 * row authorizing the account for that site — enforced both on save and at send time
 * without relying on request session state.
 */
abstract class AbstractOAuthEmailTransportProvider extends AbstractApiEmailTransportProvider
{
	public function __construct(
		EmailHttpClientFactory $httpClientFactory,
		CommunicationsSecretStore $secretStore,
		protected readonly EntityManagerInterface $entityManager,
		protected readonly ConnectedAccountTokenManager $tokenManager,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
		parent::__construct($httpClientFactory, $secretStore);
	}

	abstract public function getConnectedAccountProviderKey(): string;

	public function validateConfig(array $config): void
	{
		$accountId = $config['connectedAccountId'] ?? null;
		if (!is_numeric($accountId) || (int) $accountId <= 0) {
			throw new \InvalidArgumentException(sprintf('A valid connectedAccountId is required for %s.', $this->getLabel()));
		}
	}

	public function hasRequiredCredentials(EmailTransport $transport, CommunicationsSecretStore $secretStore): bool
	{
		$config = $transport->getConfig();
		$accountId = isset($config['connectedAccountId']) && is_numeric($config['connectedAccountId']) ? (int) $config['connectedAccountId'] : 0;
		if ($accountId <= 0) {
			return false;
		}

		try {
			$this->resolveAuthorizedAccount($transport);

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	protected function resolveAuthorizedAccount(EmailTransport $transport): ConnectedAccount
	{
		$config = $transport->getConfig();
		$accountId = isset($config['connectedAccountId']) && is_numeric($config['connectedAccountId']) ? (int) $config['connectedAccountId'] : 0;
		if ($accountId <= 0) {
			throw new \InvalidArgumentException(sprintf('Missing connectedAccountId for %s transport.', $this->getLabel()));
		}

		$account = $this->entityManager->find(ConnectedAccount::class, $accountId);
		if (!$account instanceof ConnectedAccount) {
			throw new \RuntimeException(sprintf('Connected account #%d was not found.', $accountId));
		}
		if ($account->getProvider() !== $this->getConnectedAccountProviderKey()) {
			throw new \RuntimeException(sprintf('Connected account #%d uses provider "%s", expected "%s".', $accountId, $account->getProvider(), $this->getConnectedAccountProviderKey()));
		}

		$transportSiteId = (int) $transport->getSiteId();
		if ($transportSiteId > 0) {
			$linkTable = $this->tableNames->resolve('connected_account_site_links');
			$linked = $this->connection->fetchOne(
				sprintf('SELECT 1 FROM %s WHERE account_id = :accountId AND site_id = :siteId AND enabled = TRUE LIMIT 1', $linkTable),
				['accountId' => $accountId, 'siteId' => $transportSiteId],
			);
			if (false === $linked || null === $linked) {
				throw new \RuntimeException(sprintf('Connected account #%d is not authorized for site #%d.', $accountId, $transportSiteId));
			}
		}

		return $account;
	}

	protected function getAccessToken(EmailTransport $transport): string
	{
		$account = $this->resolveAuthorizedAccount($transport);

		return $this->tokenManager->getValidAccessToken($account);
	}
}
