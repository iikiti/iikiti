<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Repository\SsoReplayAssertionRepository;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWKSet;
use Jose\Component\Signature\Algorithm\EdDSA;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\ES384;
use Jose\Component\Signature\Algorithm\ES512;
use Jose\Component\Signature\Algorithm\PS256;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\Algorithm\RS384;
use Jose\Component\Signature\Algorithm\RS512;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OIDC Authorization Code + PKCE (S256) + JWKS ID Token verification engine.
 */
class OidcClientService
{
	private const int STATE_TTL_SECONDS = 600;
	private const int DISCOVERY_CACHE_TTL = 3600;
	private const string SESSION_KEY = '_iikiti_sso_oidc_state';

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		private readonly CacheItemPoolInterface $cache,
		private readonly RequestStack $requestStack,
		private readonly SsoSecretStore $secrets,
		private readonly SsoUrlValidator $urlValidator,
		private readonly SsoReplayAssertionRepository $replayAssertions,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function discover(SsoProvider $provider, bool $forceRefresh = false): array
	{
		$config = $provider->getConfig();
		$issuer = rtrim((string) ($config['issuerUrl'] ?? ''), '/');
		if ('' === $issuer) {
			throw new \InvalidArgumentException('OIDC provider is missing issuerUrl.');
		}
		$discoveryUrl = $issuer.'/.well-known/openid-configuration';
		$discoveryUrl = $this->urlValidator->assertSafeUrl($discoveryUrl);

		$cacheKey = 'iikiti_sso_oidc_disc_'.hash('sha256', $discoveryUrl);
		$item = $this->cache->getItem($cacheKey);
		if (!$forceRefresh && $item->isHit() && \is_array($item->get())) {
			/** @var array<string, mixed> $cached */
			$cached = $item->get();

			return $cached;
		}

		$response = $this->httpClientFor($discoveryUrl)->request('GET', $discoveryUrl, ['timeout' => 10, 'max_redirects' => 0]);
		/** @var array<string, mixed> $data */
		$data = $response->toArray();
		$discoveredIssuer = rtrim((string) ($data['issuer'] ?? ''), '/');
		if ('' !== $discoveredIssuer && $discoveredIssuer !== $issuer) {
			throw new \InvalidArgumentException('OIDC discovery issuer does not match configured issuerUrl.');
		}
		$item->set($data);
		$item->expiresAfter(self::DISCOVERY_CACHE_TTL);
		$this->cache->save($item);

		return $data;
	}

	public function buildAuthorizationUrl(SsoProvider $provider, string $redirectUri, ?int $siteId, bool $forceReauth = false): string
	{
		$config = $provider->getConfig();
		$discovery = $this->discover($provider);
		$authEndpoint = (string) ($config['authorizationEndpoint'] ?? $discovery['authorization_endpoint'] ?? '');
		$clientId = (string) ($config['clientId'] ?? '');
		if ('' === $authEndpoint || '' === $clientId) {
			throw new \InvalidArgumentException('OIDC authorization_endpoint or clientId is missing.');
		}
		$authEndpoint = $this->urlValidator->assertSafeUrl($authEndpoint);

		$state = bin2hex(random_bytes(24));
		$nonce = bin2hex(random_bytes(24));
		$codeVerifier = $this->base64UrlEncode(random_bytes(32));
		$codeChallenge = $this->base64UrlEncode(hash('sha256', $codeVerifier, true));

		$session = $this->requestStack->getSession();
		$session->set(self::SESSION_KEY, [
			'state' => $state,
			'nonce' => $nonce,
			'code_verifier' => $codeVerifier,
			'provider_id' => $provider->getId(),
			'site_id' => $siteId,
			'reauth_requested_at' => $forceReauth ? time() : null,
			'expires_at' => time() + self::STATE_TTL_SECONDS,
		]);

		$scopes = $config['scopes'] ?? 'openid email profile';
		$scopeStr = \is_array($scopes) ? implode(' ', $scopes) : (string) $scopes;

		$params = [
			'response_type' => 'code',
			'client_id' => $clientId,
			'redirect_uri' => $redirectUri,
			'scope' => $scopeStr,
			'state' => $state,
			'nonce' => $nonce,
			'code_challenge' => $codeChallenge,
			'code_challenge_method' => 'S256',
		];
		if ($forceReauth) {
			$params['prompt'] = 'login';
			$params['max_age'] = '0';
		}

		$separator = str_contains($authEndpoint, '?') ? '&' : '?';

		return $authEndpoint.$separator.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	}

	public function handleCallback(SsoProvider $provider, Request $request, string $redirectUri): SsoAssertion
	{
		$error = $request->query->get('error');
		if (\is_string($error) && '' !== $error) {
			throw new \InvalidArgumentException(sprintf('OIDC provider returned error "%s".', $error));
		}

		$code = $request->query->get('code');
		$state = $request->query->get('state');
		if (!\is_string($code) || '' === $code || !\is_string($state) || '' === $state) {
			throw new \InvalidArgumentException('Missing OIDC code or state parameter.');
		}

		$session = $this->requestStack->getSession();
		$stored = $session->get(self::SESSION_KEY);
		$session->remove(self::SESSION_KEY);

		if (!\is_array($stored) ||
			($stored['expires_at'] ?? 0) < time() ||
			($stored['provider_id'] ?? null) !== $provider->getId() ||
			!\is_string($stored['state'] ?? null) ||
			!hash_equals($stored['state'], $state)) {
			throw new \InvalidArgumentException('Invalid or expired OIDC state.');
		}

		$config = $provider->getConfig();
		$discovery = $this->discover($provider);
		$tokenEndpoint = (string) ($config['tokenEndpoint'] ?? $discovery['token_endpoint'] ?? '');
		$clientId = (string) ($config['clientId'] ?? '');
		$tokenEndpoint = $this->urlValidator->assertSafeUrl($tokenEndpoint);

		$body = [
			'grant_type' => 'authorization_code',
			'code' => $code,
			'redirect_uri' => $redirectUri,
			'client_id' => $clientId,
			'code_verifier' => (string) ($stored['code_verifier'] ?? ''),
		];

		$clientSecret = $this->secrets->getClientSecret($provider);
		try {
			if (null !== $clientSecret) {
				$body['client_secret'] = $clientSecret;
			}
			$tokenResponse = $this->httpClientFor($tokenEndpoint)->request('POST', $tokenEndpoint, [
				'body' => $body,
				'timeout' => 10,
				'max_redirects' => 0,
			]);
			/** @var array<string, mixed> $tokens */
			$tokens = $tokenResponse->toArray();
		} finally {
			if (isset($body['client_secret'])) {
				sodium_memzero($body['client_secret']);
			}
			if (null !== $clientSecret) {
				sodium_memzero($clientSecret);
			}
		}

		$idToken = $tokens['id_token'] ?? null;
		if (!\is_string($idToken) || '' === $idToken) {
			throw new \InvalidArgumentException('OIDC token response did not include an id_token.');
		}

		$claims = $this->verifyIdToken(
			$provider,
			$discovery,
			$idToken,
			$clientId,
			(string) ($stored['nonce'] ?? ''),
		);

		$assertion = $this->extractAssertion($provider, $claims);
		$reauthRequestedAt = $stored['reauth_requested_at'] ?? null;
		if (\is_int($reauthRequestedAt) && (null === $assertion->authTime || $assertion->authTime < ($reauthRequestedAt - 60))) {
			throw new \InvalidArgumentException('OIDC authentication assertion is stale for forced re-authentication.');
		}

		return $assertion;
	}

	/**
	 * @param array<string, mixed> $discovery
	 *
	 * @return array<string, mixed>
	 */
	public function verifyIdToken(
		SsoProvider $provider,
		array $discovery,
		string $idToken,
		string $expectedAudience,
		string $expectedNonce,
	): array {
		$serializer = new CompactSerializer();
		$jws = $serializer->unserialize($idToken);

		$jwksUri = (string) ($provider->getConfig()['jwksUri'] ?? $discovery['jwks_uri'] ?? '');
		if ('' === $jwksUri) {
			throw new \InvalidArgumentException('OIDC provider is missing jwks_uri.');
		}

		$algorithmManager = new AlgorithmManager([
			new RS256(), new RS384(), new RS512(),
			new PS256(),
			new ES256(), new ES384(), new ES512(),
			new EdDSA(),
		]);
		$verifier = new JWSVerifier($algorithmManager);

		$jwks = $this->fetchJwks($jwksUri, false);
		$verified = $verifier->verifyWithKeySet($jws, $jwks, 0);
		if (!$verified) {
			// Single cache-bust retry in case the IdP rotated keys.
			$jwks = $this->fetchJwks($jwksUri, true);
			$verified = $verifier->verifyWithKeySet($jws, $jwks, 0);
		}
		if (!$verified) {
			throw new \InvalidArgumentException('OIDC ID token signature verification failed.');
		}

		/** @var array<string, mixed> $claims */
		$claims = json_decode((string) $jws->getPayload(), true, 512, JSON_THROW_ON_ERROR);

		$expectedIssuer = rtrim((string) ($provider->getConfig()['issuerUrl'] ?? $discovery['issuer'] ?? ''), '/');
		$actualIssuer = rtrim((string) ($claims['iss'] ?? ''), '/');
		if ('' === $expectedIssuer || $actualIssuer !== $expectedIssuer) {
			throw new \InvalidArgumentException('OIDC ID token issuer mismatch.');
		}

		$aud = $claims['aud'] ?? null;
		$audiences = \is_array($aud) ? $aud : (\is_string($aud) ? [$aud] : []);
		if (!\in_array($expectedAudience, $audiences, true)) {
			throw new \InvalidArgumentException('OIDC ID token audience mismatch.');
		}
		if (isset($claims['azp']) && $claims['azp'] !== $expectedAudience) {
			throw new \InvalidArgumentException('OIDC ID token azp mismatch.');
		}
		if (\count($audiences) > 1 && !isset($claims['azp'])) {
			throw new \InvalidArgumentException('OIDC ID token with multiple audiences must include azp.');
		}

		$now = time();
		$leeway = 60;
		$exp = $claims['exp'] ?? null;
		if (!\is_int($exp) || $exp + $leeway < $now) {
			throw new \InvalidArgumentException('OIDC ID token has expired.');
		}
		if (\array_key_exists('nbf', $claims)) {
			if (!\is_int($claims['nbf']) || $claims['nbf'] - $leeway > $now) {
				throw new \InvalidArgumentException('OIDC ID token is not yet valid.');
			}
		}

		$nonce = $claims['nonce'] ?? null;
		if (!\is_string($nonce) || !hash_equals($expectedNonce, $nonce)) {
			throw new \InvalidArgumentException('OIDC ID token nonce mismatch.');
		}

		$jti = $claims['jti'] ?? null;
		$providerId = $provider->getId();
		if (\is_string($jti) && '' !== $jti && null !== $providerId) {
			$expiresAt = \DateTimeImmutable::createFromTimestamp($exp + $leeway);
			if (!$this->replayAssertions->recordIfFresh($providerId, $jti, $expiresAt)) {
				throw new \InvalidArgumentException('OIDC ID token replay detected.');
			}
		}

		return $claims;
	}

	private function fetchJwks(string $jwksUri, bool $forceRefresh): JWKSet
	{
		$jwksUri = $this->urlValidator->assertSafeUrl($jwksUri);
		$cacheKey = 'iikiti_sso_oidc_jwks_'.hash('sha256', $jwksUri);
		$item = $this->cache->getItem($cacheKey);
		if (!$forceRefresh && $item->isHit() && \is_string($item->get())) {
			return JWKSet::createFromJson($item->get());
		}

		$json = $this->httpClientFor($jwksUri)->request('GET', $jwksUri, ['timeout' => 10, 'max_redirects' => 0])->getContent();
		$jwkSet = JWKSet::createFromJson($json);
		$item->set($json);
		$item->expiresAfter(self::DISCOVERY_CACHE_TTL);
		$this->cache->save($item);

		return $jwkSet;
	}

	/**
	 * @param array<string, mixed> $claims
	 */
	private function extractAssertion(SsoProvider $provider, array $claims): SsoAssertion
	{
		$config = $provider->getConfig();
		$subject = (string) ($claims['sub'] ?? '');
		if ('' === $subject) {
			throw new \InvalidArgumentException('OIDC ID token is missing sub claim.');
		}

		$emailClaim = (string) ($config['emailClaim'] ?? 'email');
		$usernameClaim = (string) ($config['usernameClaim'] ?? 'preferred_username');
		$groupsClaim = (string) ($config['groupsClaim'] ?? 'groups');

		$email = \is_string($claims[$emailClaim] ?? null) ? trim($claims[$emailClaim]) : null;
		$emailVerified = true === ($claims['email_verified'] ?? false);
		$username = \is_string($claims[$usernameClaim] ?? null) ? trim($claims[$usernameClaim]) : null;

		$rawGroups = $claims[$groupsClaim] ?? [];
		$groups = [];
		if (\is_array($rawGroups)) {
			foreach ($rawGroups as $g) {
				if (\is_string($g) && '' !== trim($g)) {
					$groups[] = trim($g);
				}
			}
		}

		$trustedMfa = $provider->getTrustedIdpMfaValues();

		$idpAssertedMfa = false;
		if ([] !== $trustedMfa && \is_array($claims['amr'] ?? null)) {
			foreach ($claims['amr'] as $amr) {
				if (\is_string($amr) && \in_array($amr, $trustedMfa, true)) {
					$idpAssertedMfa = true;
					break;
				}
			}
		}
		if ([] !== $trustedMfa && !$idpAssertedMfa && \is_string($claims['acr'] ?? null) && \in_array($claims['acr'], $trustedMfa, true)) {
			$idpAssertedMfa = true;
		}

		return new SsoAssertion(
			subject: $subject,
			email: '' !== (string) $email ? $email : null,
			emailVerified: $emailVerified,
			username: '' !== (string) $username ? $username : null,
			groups: array_values(array_unique($groups)),
			idpAssertedMfa: $idpAssertedMfa,
			authTime: \is_int($claims['auth_time'] ?? null) ? $claims['auth_time'] : null,
		);
	}

	private function base64UrlEncode(string $binary): string
	{
		return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
	}

	private function httpClientFor(string $url): HttpClientInterface
	{
		if ($this->httpClient instanceof MockHttpClient) {
			return $this->httpClient;
		}

		$appEnv = strtolower(trim((string) ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'prod')));
		$privateNetworkBlockedSubnets = [
			'169.254.0.0/16',
			'0.0.0.0/8',
			'fe80::/10',
			'::/128',
			'::ffff:169.254.0.0/112',
		];
		if ('prod' === $appEnv) {
			$privateNetworkBlockedSubnets = [
				...$privateNetworkBlockedSubnets,
				'127.0.0.0/8',
				'::1/128',
				'::ffff:127.0.0.0/104',
			];
		}

		if ('1' === ($_SERVER['IIKITI_SSO_ALLOW_PRIVATE_NETWORKS'] ?? $_ENV['IIKITI_SSO_ALLOW_PRIVATE_NETWORKS'] ?? '')) {
			return new NoPrivateNetworkHttpClient($this->httpClient, $privateNetworkBlockedSubnets);
		}
		$parsed = \iikiti\CMS\Url\UriHelper::parseAbsoluteAuthorityUrl($url, ['https', 'http']);
		$host = null !== $parsed ? strtolower((string) $parsed->getAsciiHost()) : '';
		$internalRaw = (string) ($_SERVER['IIKITI_SSO_INTERNAL_HOSTS'] ?? $_ENV['IIKITI_SSO_INTERNAL_HOSTS'] ?? '');
		if ('' !== $host && '' !== trim($internalRaw)) {
			$internalHosts = array_map(static fn (string $h): string => strtolower(trim($h)), explode(',', $internalRaw));
			if (in_array($host, $internalHosts, true)) {
				return new NoPrivateNetworkHttpClient($this->httpClient, $privateNetworkBlockedSubnets);
			}
		}

		return new NoPrivateNetworkHttpClient($this->httpClient);
	}
}
