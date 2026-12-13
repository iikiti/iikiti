<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorTeams\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\ExternalSubResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\ConnectedAccounts\ManualCredentialValidatingProviderInterface;
use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorTeams\Client\TeamsClientAdapterInterface;
use iikiti\Extension\ConnectorTeams\Client\TeamsGraphSdkAdapter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class TeamsConnectedAccountProvider implements ConnectedAccountProviderInterface, ManualCredentialValidatingProviderInterface
{
	public const KEY = 'microsoft_teams';

	public function __construct(
		private HttpClientInterface $httpClient,
		private TeamsClientAdapterInterface $client,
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
		return 'Microsoft Teams';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return ['Team.ReadBasic.All', 'Channel.ReadBasic.All', 'ChannelMessage.Send', 'offline_access'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return true;
	}

	#[\Override]
	public function validateManualCredential(string $credential): void
	{
		$this->urlValidator->assertValidForHosts($credential, TeamsGraphSdkAdapter::ALLOWED_WEBHOOK_HOSTS);
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['TEAMS_CLIENT_ID'] ?? ''));
		$tenant = trim($oauthClientConfig['tenant'] ?? (string) ($_ENV['TEAMS_TENANT_ID'] ?? 'common'));
		if ('' === $clientId) {
			throw new \RuntimeException('Microsoft Teams OAuth Client ID is not configured (set TEAMS_CLIENT_ID).');
		}

		return sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/authorize?', rawurlencode($tenant)).http_build_query([
			'client_id' => $clientId,
			'response_type' => 'code',
			'redirect_uri' => $redirectUri,
			'response_mode' => 'query',
			'scope' => implode(' ', $this->getRequiredScopes()),
			'state' => $state,
			'code_challenge' => $codeChallenge,
			'code_challenge_method' => 'S256',
		], '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['TEAMS_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['TEAMS_CLIENT_SECRET'] ?? ''));
		$tenant = trim($oauthClientConfig['callback_tenant'] ?? $oauthClientConfig['tenant'] ?? (string) ($_ENV['TEAMS_TENANT_ID'] ?? 'common'));

		$data = $this->httpClient->request('POST', sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', rawurlencode($tenant)), [
			'timeout' => 10,
			'max_redirects' => 0,
			'body' => [
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
				'grant_type' => 'authorization_code',
				'code' => $code,
				'redirect_uri' => $redirectUri,
				'code_verifier' => $codeVerifier,
				'scope' => implode(' ', $this->getRequiredScopes()),
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
			externalId: $tenant,
			label: 'Microsoft Teams ('.$tenant.')',
			scopes: $this->getRequiredScopes(),
			metadata: ['tenantId' => $tenant],
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['TEAMS_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['TEAMS_CLIENT_SECRET'] ?? ''));
		$tenant = trim($oauthClientConfig['tenant'] ?? (string) ($_ENV['TEAMS_TENANT_ID'] ?? 'common'));

		$data = $this->httpClient->request('POST', sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', rawurlencode($tenant)), [
			'timeout' => 10,
			'max_redirects' => 0,
			'body' => [
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
				'grant_type' => 'refresh_token',
				'refresh_token' => $refreshToken,
				'scope' => implode(' ', $this->getRequiredScopes()),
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
		$resources = [];
		foreach ($this->client->listJoinedTeams($accessToken) as $team) {
			$resources[] = new ExternalResourceDescriptor(
				resourceType: 'teams_team',
				resourceId: $team['id'],
				label: $team['displayName'],
				supportsHeadTag: false,
			);
		}

		return $resources;
	}

	#[\Override]
	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array
	{
		$subs = [];
		foreach ($this->client->listChannels($accessToken, $resourceId) as $ch) {
			$subs[] = new ExternalSubResourceDescriptor(
				subResourceType: 'teams_channel',
				subResourceId: $ch['id'],
				label: $ch['displayName'],
			);
		}

		return $subs;
	}

	#[\Override]
	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor
	{
		return null;
	}
}
