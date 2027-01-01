<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\OAuth;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Security\ApiConnection;
use iikiti\CMS\Entity\Security\OAuthAuthorizationCode;
use iikiti\CMS\Entity\Security\OAuthClient;
use iikiti\CMS\Entity\Security\OAuthRefreshToken;
use iikiti\CMS\Security\ApiConnection\AbilityRegistry;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Component\Uid\Uuid;

/**
 * OAuth 2.1 + PKCE (`S256`) authorization server backing remote MCP and API
 * clients with scoped `ApiConnection` access tokens and refresh token rotation.
 */
final readonly class OAuth21ServerService
{
	public const int AUTH_CODE_TTL_SECONDS = 300;
	public const int ACCESS_TOKEN_TTL_SECONDS = 3600;
	public const int REFRESH_TOKEN_TTL_SECONDS = 2592000; // 30 days

	public function __construct(
		private EntityManagerInterface $entityManager,
		private AbilityRegistry $abilityRegistry,
		private SudoModeGuard $sudoModeGuard,
		private AuditRecorder $auditRecorder,
	) {
	}

	public static function verifyPkceS256(string $codeVerifier, string $codeChallenge): bool
	{
		if (1 !== preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $codeVerifier)) {
			return false;
		}
		if ('' === $codeChallenge) {
			return false;
		}

		$computed = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

		return hash_equals($codeChallenge, $computed);
	}

	/**
	 * @param list<string> $redirectUris
	 * @param list<string> $allowedScopes
	 *
	 * @return array{client: OAuthClient, clientSecret: ?string}
	 */
	public function createClient(
		string $name,
		array $redirectUris,
		array $allowedScopes,
		User $creator,
		bool $confidential = false,
		string $channel = ApiConnection::CHANNEL_MCP,
	): array {
		$trimmedName = trim($name);
		if ('' === $trimmedName || mb_strlen($trimmedName) > 120) {
			throw new \InvalidArgumentException('Client name must be between 1 and 120 characters.');
		}
		if ([] === $redirectUris) {
			throw new \InvalidArgumentException('At least one redirect URI is required.');
		}
		foreach ($redirectUris as $uri) {
			if (!OAuthClient::isValidRedirectUri($uri)) {
				throw new \InvalidArgumentException(sprintf('Invalid OAuth redirect URI "%s". HTTPS is required (HTTP allowed only for loopback).', $uri));
			}
		}
		if ([] === $allowedScopes) {
			throw new \InvalidArgumentException('At least one allowed scope is required.');
		}
		if (!in_array($channel, [ApiConnection::CHANNEL_API, ApiConnection::CHANNEL_MCP, ApiConnection::CHANNEL_BOTH], true)) {
			throw new \InvalidArgumentException('Channel must be api, mcp, or both.');
		}

		$clientId = 'iik_cli_'.bin2hex(random_bytes(16));
		$plainSecret = $confidential ? 'iik_sec_'.bin2hex(random_bytes(24)) : null;
		$secretHash = null !== $plainSecret ? hash('sha256', $plainSecret) : null;

		$client = new OAuthClient(
			clientId: $clientId,
			name: $trimmedName,
			redirectUris: $redirectUris,
			allowedScopes: $allowedScopes,
			createdByUserId: (int) ($creator->getId() ?? 0),
			clientSecretHash: $secretHash,
			channel: $channel,
		);

		$this->entityManager->persist($client);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Created OAuth 2.1 client "%s" (%s)', $trimmedName, $clientId),
			'oauth_client_created',
			'oauth_client',
			$client->getId(),
			details: ['clientId' => $clientId, 'channel' => $channel, 'isPublic' => !$confidential],
		);

		return ['client' => $client, 'clientSecret' => $plainSecret];
	}

	/**
	 * @param list<string> $scopes
	 */
	public function issueAuthorizationCode(
		OAuthClient $client,
		User $user,
		string $redirectUri,
		array $scopes,
		string $codeChallenge,
		string $codeChallengeMethod,
	): string {
		if (!$client->isActive()) {
			throw new \InvalidArgumentException('OAuth client is revoked.');
		}
		if ('S256' !== $codeChallengeMethod) {
			throw new \InvalidArgumentException('Only PKCE code_challenge_method=S256 is supported.');
		}
		if ('' === trim($codeChallenge)) {
			throw new \InvalidArgumentException('code_challenge is required.');
		}
		if (!$client->isRedirectUriAllowed($redirectUri)) {
			throw new \InvalidArgumentException('Redirect URI does not match any registered client URI.');
		}

		$requested = [] !== $scopes ? array_values(array_unique($scopes)) : $client->getAllowedScopes();
		$unauthorized = array_diff($requested, $client->getAllowedScopes());
		if ([] !== $unauthorized) {
			throw new \InvalidArgumentException(sprintf('Requested scopes are not allowed for this client: %s', implode(', ', $unauthorized)));
		}

		$sudoScopes = $this->abilityRegistry->extractSudoAbilities($requested);
		if ([] !== $sudoScopes) {
			// Granting sudo-flagged scopes via OAuth requires interactive Sudo Mode.
			$this->sudoModeGuard->requireRecentAuthentication(null);
		}

		$plainCode = 'iik_code_'.bin2hex(random_bytes(24));
		$expiresAt = new \DateTimeImmutable(sprintf('+%d seconds', self::AUTH_CODE_TTL_SECONDS), new \DateTimeZone('UTC'));

		$code = new OAuthAuthorizationCode(
			codeHash: hash('sha256', $plainCode),
			clientId: $client->getClientId(),
			userId: (int) ($user->getId() ?? 0),
			redirectUri: $redirectUri,
			scopes: $requested,
			sudoScopes: $sudoScopes,
			codeChallenge: $codeChallenge,
			codeChallengeMethod: 'S256',
			expiresAt: $expiresAt,
		);

		$this->entityManager->persist($code);
		$this->entityManager->flush();

		return $plainCode;
	}

	/**
	 * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
	 */
	public function exchangeAuthorizationCode(
		string $clientId,
		string $plainCode,
		string $redirectUri,
		string $codeVerifier,
		?string $clientSecret = null,
	): array {
		$client = $this->findActiveClientOrFail($clientId, $clientSecret);

		$code = $this->entityManager->getRepository(OAuthAuthorizationCode::class)->findOneBy([
			'codeHash' => hash('sha256', $plainCode),
		]);
		if (!$code instanceof OAuthAuthorizationCode) {
			throw new \InvalidArgumentException('Invalid authorization code.');
		}
		if ($code->isConsumed()) {
			// Replay detected: revoke active refresh tokens for this client/user.
			$this->revokeAllForClientUser($clientId, $code->getUserId());
			throw new \InvalidArgumentException('Authorization code has already been used.');
		}
		if ($code->isExpired() || $code->getClientId() !== $clientId || $code->getRedirectUri() !== $redirectUri) {
			throw new \InvalidArgumentException('Authorization code is expired or mismatched.');
		}
		if (!self::verifyPkceS256($codeVerifier, $code->getCodeChallenge())) {
			throw new \InvalidArgumentException('PKCE verification failed.');
		}

		$code->consume();

		return $this->mintTokenPair($client, $code->getUserId(), $code->getScopes(), $code->getSudoScopes());
	}

	/**
	 * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
	 */
	public function refreshAccessToken(string $clientId, string $plainRefreshToken, ?string $clientSecret = null): array
	{
		$client = $this->findActiveClientOrFail($clientId, $clientSecret);
		$existing = $this->entityManager->getRepository(OAuthRefreshToken::class)->findOneBy([
			'tokenHash' => hash('sha256', $plainRefreshToken),
		]);
		if (!$existing instanceof OAuthRefreshToken || !$existing->isActive() || $existing->getClientId() !== $clientId) {
			throw new \InvalidArgumentException('Invalid or expired refresh token.');
		}

		// Rotate refresh token and revoke previous ApiConnection.
		$existing->revoke();
		$oldConnection = $this->entityManager->getRepository(ApiConnection::class)->find($existing->getApiConnectionId());
		if ($oldConnection instanceof ApiConnection) {
			$oldConnection->revoke();
		}

		$sudoScopes = $this->abilityRegistry->extractSudoAbilities($existing->getScopes());

		return $this->mintTokenPair($client, $existing->getUserId(), $existing->getScopes(), $sudoScopes);
	}

	public function revokeToken(string $token): void
	{
		if ('' === $token) {
			return;
		}
		$hash = hash('sha256', $token);
		$changed = false;

		$connection = $this->entityManager->getRepository(ApiConnection::class)->findOneBy(['tokenHash' => $hash]);
		if ($connection instanceof ApiConnection && $connection->isActive()) {
			$connection->revoke();
			$changed = true;
		}

		$refresh = $this->entityManager->getRepository(OAuthRefreshToken::class)->findOneBy(['tokenHash' => $hash]);
		if ($refresh instanceof OAuthRefreshToken && $refresh->isActive()) {
			$refresh->revoke();
			$linkedConn = $this->entityManager->getRepository(ApiConnection::class)->find($refresh->getApiConnectionId());
			if ($linkedConn instanceof ApiConnection) {
				$linkedConn->revoke();
			}
			$changed = true;
		}

		if ($changed) {
			$this->entityManager->flush();
			$this->auditRecorder->record('Revoked OAuth 2.1 token', 'oauth_token_revoked', 'oauth_token', null);
		}
	}

	private function findActiveClientOrFail(string $clientId, ?string $clientSecret): OAuthClient
	{
		$client = $this->entityManager->getRepository(OAuthClient::class)->findOneBy(['clientId' => $clientId]);
		if (!$client instanceof OAuthClient || !$client->isActive()) {
			throw new \InvalidArgumentException('Invalid or revoked OAuth client.');
		}

		$secretHash = $client->getClientSecretHash();
		if (null !== $secretHash) {
			if (null === $clientSecret || '' === $clientSecret || !hash_equals($secretHash, hash('sha256', $clientSecret))) {
				throw new \InvalidArgumentException('Client authentication failed.');
			}
		}

		return $client;
	}

	/**
	 * @param list<string> $scopes
	 * @param list<string> $sudoScopes
	 *
	 * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
	 */
	private function mintTokenPair(OAuthClient $client, int $userId, array $scopes, array $sudoScopes): array
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$prefix = ApiConnection::CHANNEL_MCP === $client->getChannel() ? ApiConnection::PREFIX_MCP : ApiConnection::PREFIX_API;
		$accessToken = $prefix.bin2hex(random_bytes(24));

		$connection = new ApiConnection(
			uuid: Uuid::v4()->toRfc4122(),
			name: sprintf('OAuth: %s', $client->getName()),
			ownerUserId: $userId,
			createdByUserId: $userId,
			channel: $client->getChannel(),
			tokenPrefix: substr($accessToken, 0, strlen($prefix) + 8),
			tokenHash: hash('sha256', $accessToken),
			abilities: $scopes,
			grantedSudoAbilities: $sudoScopes,
			expiresAt: $now->modify(sprintf('+%d seconds', self::ACCESS_TOKEN_TTL_SECONDS)),
			description: sprintf('Issued via OAuth 2.1 client %s', $client->getClientId()),
		);
		$this->entityManager->persist($connection);
		$this->entityManager->flush();

		$plainRefresh = 'iik_ref_'.bin2hex(random_bytes(24));
		$refresh = new OAuthRefreshToken(
			tokenHash: hash('sha256', $plainRefresh),
			clientId: $client->getClientId(),
			apiConnectionId: (int) $connection->getId(),
			userId: $userId,
			scopes: $scopes,
			expiresAt: $now->modify(sprintf('+%d seconds', self::REFRESH_TOKEN_TTL_SECONDS)),
		);
		$this->entityManager->persist($refresh);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Issued OAuth 2.1 token pair for client %s', $client->getClientId()),
			'oauth_token_issued',
			'api_connection',
			$connection->getId(),
			details: ['clientId' => $client->getClientId(), 'scopes' => $scopes],
		);

		return [
			'access_token' => $accessToken,
			'token_type' => 'Bearer',
			'expires_in' => self::ACCESS_TOKEN_TTL_SECONDS,
			'scope' => implode(' ', $scopes),
			'refresh_token' => $plainRefresh,
		];
	}

	private function revokeAllForClientUser(string $clientId, int $userId): void
	{
		$tokens = $this->entityManager->getRepository(OAuthRefreshToken::class)->findBy([
			'clientId' => $clientId,
			'userId' => $userId,
		]);
		foreach ($tokens as $token) {
			if (!$token->isActive()) {
				continue;
			}
			$token->revoke();
			$conn = $this->entityManager->getRepository(ApiConnection::class)->find($token->getApiConnectionId());
			if ($conn instanceof ApiConnection) {
				$conn->revoke();
			}
		}
		$this->entityManager->flush();
	}
}
