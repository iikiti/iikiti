<?php

declare(strict_types=1);

namespace iikiti\Extension\MailMicrosoft365\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class Microsoft365ConnectedAccountProvider implements ConnectedAccountProviderInterface
{
	public const string KEY = 'microsoft_365';

	public function __construct(
		private HttpClientInterface $httpClient,
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function getLabel(): string
	{
		return 'Microsoft 365 (Exchange Online)';
	}

	public function getAuthType(): string
	{
		return 'oauth2';
	}

	public function getRequiredScopes(): array
	{
		return ['Mail.Send', 'User.Read', 'offline_access'];
	}

	public function supportsManualResource(): bool
	{
		return false;
	}

	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['M365_CLIENT_ID'] ?? ''));
		$tenant = self::normalizeTenant(trim($oauthClientConfig['tenant'] ?? (string) ($_ENV['M365_TENANT_ID'] ?? 'common')));
		if ('' === $clientId) {
			throw new \RuntimeException('Microsoft 365 OAuth Client ID is not configured (set M365_CLIENT_ID).');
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

	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['M365_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['M365_CLIENT_SECRET'] ?? ''));
		$tenant = self::normalizeTenant(trim($oauthClientConfig['callback_tenant'] ?? $oauthClientConfig['tenant'] ?? (string) ($_ENV['M365_TENANT_ID'] ?? 'common')));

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

		$accessToken = is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
		if ('' === $accessToken) {
			throw new \RuntimeException('Microsoft 365 OAuth token exchange did not return an access_token.');
		}
		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		$externalId = $tenant;
		$label = 'Microsoft 365';
		try {
			$me = $this->httpClient->request('GET', 'https://graph.microsoft.com/v1.0/me', [
				'timeout' => 5,
				'max_redirects' => 0,
				'headers' => ['Authorization' => 'Bearer '.$accessToken],
			])->toArray(false);
			$email = is_string($me['mail'] ?? null) && '' !== $me['mail'] ? $me['mail'] : (is_string($me['userPrincipalName'] ?? null) ? $me['userPrincipalName'] : null);
			if (null !== $email && '' !== $email) {
				$externalId = $email;
				$label = 'Microsoft 365 ('.$email.')';
			}
		} catch (\Throwable) {
			// Best-effort mailbox discovery.
		}

		return new ConnectedAccountTokenSet(
			accessToken: $accessToken,
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
			externalId: $externalId,
			label: $label,
			scopes: $this->getRequiredScopes(),
			metadata: ['tenantId' => $tenant],
		);
	}

	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['M365_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['M365_CLIENT_SECRET'] ?? ''));
		$tenant = self::normalizeTenant(trim($oauthClientConfig['tenant'] ?? (string) ($_ENV['M365_TENANT_ID'] ?? 'common')));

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

		$accessToken = is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
		if ('' === $accessToken) {
			throw new \RuntimeException('Microsoft 365 OAuth refresh did not return an access_token.');
		}
		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: $accessToken,
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : $refreshToken,
			expiresAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
		);
	}

	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		return [];
	}

	public function listSubResources(ConnectedAccount $account, string $accessToken, string $resourceId): array
	{
		return [];
	}

	public function buildHeadTagDescriptor(ConnectedAccountSiteLink $link): ?HeadTagDescriptor
	{
		return null;
	}

	private static function normalizeTenant(string $tenant): string
	{
		if (1 !== preg_match('/^(common|organizations|consumers|[0-9a-f-]{36}|[a-z0-9-]+(\.[a-z0-9-]+)+)$/iD', $tenant)) {
			throw new \InvalidArgumentException(sprintf('Invalid Microsoft Entra tenant identifier "%s".', $tenant));
		}

		return $tenant;
	}
}
