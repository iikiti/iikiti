<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorHubSpot\Client\HubSpotClientAdapterInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class HubSpotConnectedAccountProvider implements ConnectedAccountProviderInterface
{
	public const KEY = 'hubspot';
	private const AUTH_URL = 'https://app.hubspot.com/oauth/authorize';
	private const TOKEN_URL = 'https://api.hubapi.com/oauth/v1/token';

	public function __construct(
		private HttpClientInterface $httpClient,
		private HubSpotClientAdapterInterface $client,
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
		return 'HubSpot';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return [
			'crm.objects.contacts.read',
			'crm.objects.contacts.write',
			'crm.objects.deals.read',
			'crm.objects.deals.write',
			'crm.schemas.contacts.read',
		];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return false;
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['HUBSPOT_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('HubSpot OAuth Client ID is not configured (set HUBSPOT_CLIENT_ID).');
		}

		return self::AUTH_URL.'?'.http_build_query([
			'client_id' => $clientId,
			'redirect_uri' => $redirectUri,
			'scope' => implode(' ', $this->getRequiredScopes()),
			'state' => $state,
		], '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['HUBSPOT_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['HUBSPOT_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'body' => [
				'grant_type' => 'authorization_code',
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
				'redirect_uri' => $redirectUri,
				'code' => $code,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 1800;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
			label: 'HubSpot CRM',
			scopes: $this->getRequiredScopes(),
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['HUBSPOT_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['HUBSPOT_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'body' => [
				'grant_type' => 'refresh_token',
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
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
		foreach ($this->client->listDealPipelines($accessToken) as $p) {
			$out[] = new ExternalResourceDescriptor('hubspot_pipeline', $p['id'], $p['label'], supportsHeadTag: false);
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
