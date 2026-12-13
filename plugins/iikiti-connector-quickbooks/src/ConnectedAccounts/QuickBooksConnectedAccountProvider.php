<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorQuickBooks\Client\QuickBooksClientAdapterInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class QuickBooksConnectedAccountProvider implements ConnectedAccountProviderInterface
{
	public const KEY = 'quickbooks';
	private const AUTH_URL = 'https://appcenter.intuit.com/connect/oauth2';
	private const TOKEN_URL = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

	public function __construct(
		private HttpClientInterface $httpClient,
		private QuickBooksClientAdapterInterface $client,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'QuickBooks Online';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return ['com.intuit.quickbooks.accounting'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return false;
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['QUICKBOOKS_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('QuickBooks OAuth Client ID is not configured (set QUICKBOOKS_CLIENT_ID).');
		}

		return self::AUTH_URL.'?'.http_build_query([
			'client_id' => $clientId,
			'response_type' => 'code',
			'scope' => implode(' ', $this->getRequiredScopes()),
			'redirect_uri' => $redirectUri,
			'state' => $state,
		], '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['QUICKBOOKS_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['QUICKBOOKS_CLIENT_SECRET'] ?? ''));
		$realmId = trim($oauthClientConfig['callback_realmId'] ?? '');

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'auth_basic' => [$clientId, $clientSecret],
			'body' => [
				'grant_type' => 'authorization_code',
				'code' => $code,
				'redirect_uri' => $redirectUri,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
			externalId: '' !== $realmId ? $realmId : null,
			label: '' !== $realmId ? 'QuickBooks ('.$realmId.')' : 'QuickBooks Online',
			scopes: $this->getRequiredScopes(),
			metadata: '' !== $realmId ? ['realmId' => $realmId] : [],
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['QUICKBOOKS_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['QUICKBOOKS_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'auth_basic' => [$clientId, $clientSecret],
			'body' => [
				'grant_type' => 'refresh_token',
				'refresh_token' => $refreshToken,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : $refreshToken,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
		);
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		$realmId = is_string($account->getMetadata()['realmId'] ?? null) ? $account->getMetadata()['realmId'] : (string) $account->getExternalId();
		if ('' === $realmId) {
			return [];
		}
		$sandbox = (bool) ($account->getMetadata()['sandbox'] ?? false);
		$out = [];
		foreach ($this->client->listIncomeAccounts($accessToken, $realmId, $sandbox) as $acct) {
			$out[] = new ExternalResourceDescriptor('qbo_income_account', $acct['id'], $acct['name'], supportsHeadTag: false);
		}

		return $out;
	}

	#[\Override]
	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array
	{
		return [];
	}

	#[\Override]
	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor
	{
		return null;
	}
}
