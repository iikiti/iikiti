<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorXero\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorXero\Client\XeroClientAdapterInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class XeroConnectedAccountProvider implements ConnectedAccountProviderInterface
{
	public const KEY = 'xero';
	private const AUTH_URL = 'https://login.xero.com/identity/connect/authorize';
	private const TOKEN_URL = 'https://identity.xero.com/connect/token';

	public function __construct(
		private HttpClientInterface $httpClient,
		private XeroClientAdapterInterface $client,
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
		return 'Xero';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return ['offline_access', 'accounting.transactions', 'accounting.contacts', 'accounting.settings.read'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return false;
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['XERO_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('Xero OAuth Client ID is not configured (set XERO_CLIENT_ID).');
		}

		return self::AUTH_URL.'?'.http_build_query([
			'response_type' => 'code',
			'client_id' => $clientId,
			'redirect_uri' => $redirectUri,
			'scope' => implode(' ', $this->getRequiredScopes()),
			'state' => $state,
			'code_challenge' => $codeChallenge,
			'code_challenge_method' => 'S256',
		], '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['XERO_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['XERO_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'auth_basic' => [$clientId, $clientSecret],
			'body' => [
				'grant_type' => 'authorization_code',
				'code' => $code,
				'redirect_uri' => $redirectUri,
				'code_verifier' => $codeVerifier,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 1800;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
			label: 'Xero Accounting',
			scopes: $this->getRequiredScopes(),
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['XERO_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['XERO_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'auth_basic' => [$clientId, $clientSecret],
			'body' => [
				'grant_type' => 'refresh_token',
				'refresh_token' => $refreshToken,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 1800;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : $refreshToken,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
		);
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		$out = [];
		foreach ($this->client->listTenants($accessToken) as $tenant) {
			$out[] = new ExternalResourceDescriptor('xero_tenant', $tenant['tenantId'], $tenant['tenantName'], supportsHeadTag: false);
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
