<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsConstantContact\ConnectedAccounts;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenSet;
use iikiti\CMS\ConnectedAccounts\ExternalResourceDescriptor;
use iikiti\CMS\ConnectedAccounts\HeadTagDescriptor;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ConstantContactConnectedAccountProvider implements ConnectedAccountProviderInterface
{
	public const KEY = 'constant_contact';
	private const AUTH_URL = 'https://authz.constantcontact.com/oauth2/default/v1/authorize';
	private const TOKEN_URL = 'https://authz.constantcontact.com/oauth2/default/v1/token';
	private const API_BASE = 'https://api.cc.email/v3';

	public function __construct(private HttpClientInterface $httpClient)
	{
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Constant Contact';
	}

	#[\Override]
	public function getAuthType(): string
	{
		return 'oauth2';
	}

	#[\Override]
	public function getRequiredScopes(): array
	{
		return ['contact_data', 'offline_access'];
	}

	#[\Override]
	public function supportsManualResource(): bool
	{
		return false;
	}

	#[\Override]
	public function buildAuthorizationUrl(string $state, string $codeChallenge, string $redirectUri, array $oauthClientConfig): string
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['CONSTANT_CONTACT_CLIENT_ID'] ?? ''));
		if ('' === $clientId) {
			throw new \RuntimeException('Constant Contact OAuth Client ID is not configured (set CONSTANT_CONTACT_CLIENT_ID).');
		}

		return self::AUTH_URL.'?'.http_build_query([
			'client_id' => $clientId,
			'redirect_uri' => $redirectUri,
			'response_type' => 'code',
			'scope' => implode(' ', $this->getRequiredScopes()),
			'state' => $state,
			'code_challenge' => $codeChallenge,
			'code_challenge_method' => 'S256',
		], '', '&', PHP_QUERY_RFC3986);
	}

	#[\Override]
	public function exchangeCode(string $code, string $codeVerifier, string $redirectUri, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['CONSTANT_CONTACT_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['CONSTANT_CONTACT_CLIENT_SECRET'] ?? ''));
		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'auth_basic' => [$clientId, $clientSecret],
			'body' => [
				'grant_type' => 'authorization_code',
				'code' => $code,
				'redirect_uri' => $redirectUri,
				'code_verifier' => $codeVerifier,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
			label: 'Constant Contact',
			scopes: $this->getRequiredScopes(),
		);
	}

	#[\Override]
	public function refreshAccessToken(string $refreshToken, array $oauthClientConfig): ConnectedAccountTokenSet
	{
		$clientId = trim($oauthClientConfig['clientId'] ?? (string) ($_ENV['CONSTANT_CONTACT_CLIENT_ID'] ?? ''));
		$clientSecret = trim($oauthClientConfig['clientSecret'] ?? (string) ($_ENV['CONSTANT_CONTACT_CLIENT_SECRET'] ?? ''));
		$data = $this->httpClient->request('POST', self::TOKEN_URL, [
			'timeout' => 10,
			'auth_basic' => [$clientId, $clientSecret],
			'body' => [
				'grant_type' => 'refresh_token',
				'refresh_token' => $refreshToken,
			],
		])->toArray(true);

		$expiresIn = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 3600;

		return new ConnectedAccountTokenSet(
			accessToken: (string) ($data['access_token'] ?? ''),
			refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
			expiresAt: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', max(60, $expiresIn))),
		);
	}

	#[\Override]
	public function listResources(ConnectedAccount $account, string $accessToken): array
	{
		$data = $this->httpClient->request('GET', self::API_BASE.'/contact_lists', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(false);

		$resources = [];
		foreach ((array) ($data['lists'] ?? []) as $list) {
			if (!is_array($list) || !is_string($list['list_id'] ?? null)) {
				continue;
			}
			$resources[] = new ExternalResourceDescriptor(
				resourceType: 'constant_contact_list',
				resourceId: $list['list_id'],
				label: is_string($list['name'] ?? null) ? $list['name'] : $list['list_id'],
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
