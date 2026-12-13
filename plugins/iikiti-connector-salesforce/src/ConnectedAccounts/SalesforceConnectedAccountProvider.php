<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorSalesforce\Client\SalesforceHttpClientAdapter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SalesforceConnectedAccountProvider implements ConnectedAccountProviderInterface
{
	public const KEY = 'salesforce';
	private const AUTH_URL = 'https://login.salesforce.com/services/oauth2/authorize';
	private const TOKEN_URL = 'https://login.salesforce.com/services/oauth2/token';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ConnectorWebhookUrlValidator $urlValidator,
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
		return 'Salesforce';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return ['api', 'refresh_token'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return false;
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['SALESFORCE_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('Salesforce OAuth Client ID is not configured (set SALESFORCE_CLIENT_ID).');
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
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['SALESFORCE_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['SALESFORCE_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'body' => [
				'grant_type' => 'authorization_code',
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
				'redirect_uri' => $redirectUri,
				'code' => $code,
				'code_verifier' => $codeVerifier,
			],
		])->toArray(true);

		$instanceUrl = is_string($data['instance_url'] ?? null) ? trim($data['instance_url']) : '';
		if ('' !== $instanceUrl) {
			$instanceUrl = $this->urlValidator->assertValidForHosts($instanceUrl, SalesforceHttpClientAdapter::ALLOWED_INSTANCE_HOSTS);
		}

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify('+3600 seconds'),
			externalId: is_string($data['id'] ?? null) ? $data['id'] : null,
			label: 'Salesforce Org',
			scopes: $this->getRequiredScopes(),
			metadata: '' !== $instanceUrl ? ['instance_url' => $instanceUrl] : [],
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['SALESFORCE_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['SALESFORCE_CLIENT_SECRET'] ?? ''));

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

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: $refreshToken,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify('+3600 seconds'),
		);
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		return [
			new ExternalResourceDescriptor('salesforce_sobject', 'Lead', 'Lead', supportsHeadTag: false),
			new ExternalResourceDescriptor('salesforce_sobject', 'Contact', 'Contact', supportsHeadTag: false),
			new ExternalResourceDescriptor('salesforce_sobject', 'Account', 'Account', supportsHeadTag: false),
			new ExternalResourceDescriptor('salesforce_sobject', 'Opportunity', 'Opportunity', supportsHeadTag: false),
		];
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
