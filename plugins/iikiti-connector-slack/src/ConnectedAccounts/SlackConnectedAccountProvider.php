<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\ConnectedAccounts\ManualCredentialValidatingProviderInterface;
use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorSlack\Client\SlackClientAdapterInterface;
use iikiti\Extension\ConnectorSlack\Client\SlackHttpClientAdapter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SlackConnectedAccountProvider implements ConnectedAccountProviderInterface, ManualCredentialValidatingProviderInterface
{
	public const KEY = 'slack';
	private const AUTH_URL = 'https://slack.com/oauth/v2/authorize';
	private const TOKEN_URL = 'https://slack.com/api/oauth.v2.access';

	public function __construct(
		private HttpClientInterface $httpClient,
		private SlackClientAdapterInterface $client,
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
		return 'Slack';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return ['channels:read', 'groups:read', 'chat:write'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return true;
	}

	#[\Override]
	public function validateManualCredential(string $credential): void
	{
		$this->urlValidator->assertValidForHosts($credential, SlackHttpClientAdapter::ALLOWED_WEBHOOK_HOSTS);
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['SLACK_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('Slack OAuth Client ID is not configured (set SLACK_CLIENT_ID).');
		}

		return self::AUTH_URL.'?'.http_build_query([
			'client_id' => $clientId,
			'scope' => implode(',', $this->getRequiredScopes()),
			'redirect_uri' => $redirectUri,
			'state' => $state,
		], '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['SLACK_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['SLACK_CLIENT_SECRET'] ?? ''));

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'max_redirects' => 0,
			'body' => [
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
				'code' => $code,
				'redirect_uri' => $redirectUri,
			],
		])->toArray(true);

		if (!(bool) ($data['ok'] ?? false)) {
			throw new \RuntimeException(sprintf('Slack OAuth exchange failed: %s', is_string($data['error'] ?? null) ? $data['error'] : 'unknown_error'));
		}

		$team = is_array($data['team'] ?? null) ? $data['team'] : [];
		$teamId = is_string($team['id'] ?? null) ? $team['id'] : null;
		$teamName = is_string($team['name'] ?? null) ? $team['name'] : 'Slack Workspace';

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: is_numeric($data['expires_in'] ?? null) ?
				new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, (int) $data['expires_in']))) :
				null,
			externalId: $teamId,
			label: $teamName,
			scopes: $this->getRequiredScopes(),
			metadata: array_filter([
				'teamId' => $teamId,
				'botUserId' => is_string($data['bot_user_id'] ?? null) ? $data['bot_user_id'] : null,
			], static fn (mixed $v): bool => null !== $v),
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['SLACK_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['SLACK_CLIENT_SECRET'] ?? ''));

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

		if (!(bool) ($data['ok'] ?? false) || !is_string($data['access_token'] ?? null) || '' === $data['access_token']) {
			throw new \RuntimeException(sprintf('Slack token refresh failed: %s', is_string($data['error'] ?? null) ? $data['error'] : 'empty_access_token'));
		}

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 43200;

		return new ConnectedAccountTokenSet(
			accessToken: $data['access_token'],
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : $refreshToken,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
		);
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		$resources = [];
		foreach ($this->client->listChannels($accessToken) as $ch) {
			$resources[] = new ExternalResourceDescriptor(
				resourceType: 'slack_channel',
				resourceId: $ch['id'],
				label: $ch['name'],
				supportsHeadTag: false,
			);
		}

		return $resources;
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
