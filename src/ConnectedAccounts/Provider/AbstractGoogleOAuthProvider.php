<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts\Provider;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Shared Google OAuth 2.0 (Authorization Code + PKCE S256) base for GA4 and GTM providers.
 */
abstract class AbstractGoogleOAuthProvider implements ConnectedAccountProviderInterface
{
	private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
	private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	private const USERINFO_URL = 'https://www.googleapis.com/oauth2/v2/userinfo';

	public function __construct(
		protected readonly HttpClientInterface $httpClient,
	) {
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return true;
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['GOOGLE_OAUTH_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('Google OAuth Client ID is not configured (set GOOGLE_OAUTH_CLIENT_ID).');
		}

		$params = [
			'client_id' => $clientId,
			'redirect_uri' => $redirectUri,
			'response_type' => 'code',
			'scope' => implode(' ', array_unique([...$this->getRequiredScopes(), 'openid', 'email'])),
			'access_type' => 'offline',
			'prompt' => 'consent',
			'state' => $state,
			'code_challenge' => $codeChallenge,
			'code_challenge_method' => 'S256',
		];

		return self::AUTH_URL.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['GOOGLE_OAUTH_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['GOOGLE_OAUTH_CLIENT_SECRET'] ?? ''));
		if ('' === $clientId || '' === $clientSecret) {
			throw new \RuntimeException('Google OAuth client credentials are not configured.');
		}

		$response = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'body' => [
				'grant_type' => 'authorization_code',
				'code' => $code,
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
				'redirect_uri' => $redirectUri,
				'code_verifier' => $codeVerifier,
			],
		]);
		$data = $response->toArray(true);
		$accessToken = is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
		if ('' === $accessToken) {
			throw new \RuntimeException('Google OAuth token exchange did not return an access_token.');
		}

		$refreshToken = is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null;
		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;
		$expiresAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', max(60, $expiresIn)));
		$scopes = is_string($data['scope'] ?? null) ? array_values(array_filter(explode(' ', $data['scope']), static fn (string $s): bool => '' !== $s)) : $this->getRequiredScopes();

		$externalId = null;
		$label = null;
		try {
			$userInfo = $this->httpClient->request('GET', self::USERINFO_URL, [
				'timeout' => 5,
				'headers' => ['Authorization' => 'Bearer '.$accessToken],
			])->toArray(false);
			if (is_string($userInfo['email'] ?? null) && '' !== $userInfo['email']) {
				$externalId = $userInfo['email'];
				$label = sprintf('%s (%s)', $this->getLabel(), $userInfo['email']);
			}
		} catch (\Throwable) {
			// Best-effort email discovery.
		}

		return new ConnectedAccountTokenSet(
			accessToken: $accessToken,
			refreshToken: $refreshToken,
			expiresAt: $expiresAt,
			externalId: $externalId,
			label: $label ?? $this->getLabel(),
			scopes: $scopes,
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['GOOGLE_OAUTH_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['GOOGLE_OAUTH_CLIENT_SECRET'] ?? ''));
		if ('' === $clientId || '' === $clientSecret) {
			throw new \RuntimeException('Google OAuth client credentials are not configured.');
		}

		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'body' => [
				'grant_type' => 'refresh_token',
				'refresh_token' => $refreshToken,
				'client_id' => $clientId,
				'client_secret' => $clientSecret,
			],
		])->toArray(true);

		$accessToken = is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
		if ('' === $accessToken) {
			throw new \RuntimeException('Google OAuth refresh did not return an access_token.');
		}
		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: $accessToken,
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
		);
	}
}
