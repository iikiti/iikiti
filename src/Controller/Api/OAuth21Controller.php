<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Security\ApiConnection;
use iikiti\CMS\Entity\Security\OAuthClient;
use iikiti\CMS\Security\ApiConnection\AbilityRegistry;
use iikiti\CMS\Security\OAuth\OAuth21ServerService;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OAuth 2.1 + PKCE (`S256`) metadata, client registration, authorization,
 * token issuance/refresh, and revocation endpoints for remote MCP clients.
 */
final class OAuth21Controller extends AbstractController
{
	public function __construct(
		private readonly OAuth21ServerService $oauthServer,
		private readonly AbilityRegistry $abilityRegistry,
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/.well-known/oauth-protected-resource', name: 'oauth_protected_resource_metadata', methods: ['GET'])]
	public function protectedResourceMetadata(Request $request): JsonResponse
	{
		$origin = $request->getSchemeAndHttpHost();
		$scopes = array_map(static fn (array $entry): string => $entry['key'], $this->abilityRegistry->all());

		return $this->json([
			'resource' => $origin.'/api/mcp',
			'authorization_servers' => [$origin],
			'bearer_methods_supported' => ['header'],
			'scopes_supported' => $scopes,
		]);
	}

	#[Route('/.well-known/oauth-authorization-server', name: 'oauth_authorization_server_metadata', methods: ['GET'])]
	public function authorizationServerMetadata(Request $request): JsonResponse
	{
		$origin = $request->getSchemeAndHttpHost();
		$scopes = array_map(static fn (array $entry): string => $entry['key'], $this->abilityRegistry->all());

		return $this->json([
			'issuer' => $origin,
			'authorization_endpoint' => $origin.'/api/oauth/authorize',
			'token_endpoint' => $origin.'/api/oauth/token',
			'revocation_endpoint' => $origin.'/api/oauth/revoke',
			'response_types_supported' => ['code'],
			'grant_types_supported' => ['authorization_code', 'refresh_token'],
			'code_challenge_methods_supported' => ['S256'],
			'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post'],
			'scopes_supported' => $scopes,
		]);
	}

	#[Route('/api/admin/oauth/clients', name: 'api_admin_oauth_clients_list', methods: ['GET'])]
	public function listClients(): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$clients = $this->entityManager->getRepository(OAuthClient::class)->findBy([], ['createdAt' => 'DESC']);
		$items = array_map(static fn (OAuthClient $c): array => $c->toPublicArray(), $clients);

		return $this->json(['items' => $items, 'total' => count($items)]);
	}

	#[Route('/api/admin/oauth/clients', name: 'api_admin_oauth_clients_create', methods: ['POST'])]
	public function createClient(Request $request): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			return $this->json(['error' => 'Global administrator access required.'], Response::HTTP_FORBIDDEN);
		}
		$data = $request->toArray();
		$name = is_string($data['name'] ?? null) ? $data['name'] : '';
		/** @var list<string> $redirectUris */
		$redirectUris = is_array($data['redirectUris'] ?? null) ? array_values(array_filter($data['redirectUris'], 'is_string')) : [];
		/** @var list<string> $allowedScopes */
		$allowedScopes = is_array($data['allowedScopes'] ?? null) ? array_values(array_filter($data['allowedScopes'], 'is_string')) : [];
		$confidential = (bool) ($data['confidential'] ?? false);
		$channel = is_string($data['channel'] ?? null) ? strtolower(trim($data['channel'])) : ApiConnection::CHANNEL_MCP;

		try {
			$result = $this->oauthServer->createClient($name, $redirectUris, $allowedScopes, $user, $confidential, $channel);
			$payload = $result['client']->toPublicArray();
			if (null !== $result['clientSecret']) {
				$payload['clientSecret'] = $result['clientSecret'];
			}

			return $this->json($payload, Response::HTTP_CREATED);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/api/oauth/authorize', name: 'api_oauth_authorize', methods: ['POST'])]
	public function authorize(Request $request): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}
		$data = $request->toArray();
		$clientId = is_string($data['client_id'] ?? null) ? $data['client_id'] : '';
		$redirectUri = is_string($data['redirect_uri'] ?? null) ? $data['redirect_uri'] : '';
		$codeChallenge = is_string($data['code_challenge'] ?? null) ? $data['code_challenge'] : '';
		$codeChallengeMethod = is_string($data['code_challenge_method'] ?? null) ? $data['code_challenge_method'] : 'S256';
		$rawScope = $data['scope'] ?? '';
		$scopes = is_string($rawScope) ? array_values(array_filter(explode(' ', $rawScope), static fn (string $s): bool => '' !== $s)) : (is_array($rawScope) ? array_values(array_filter($rawScope, 'is_string')) : []);

		$client = $this->entityManager->getRepository(OAuthClient::class)->findOneBy(['clientId' => $clientId]);
		if (!$client instanceof OAuthClient) {
			return $this->json(['error' => 'invalid_client'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$code = $this->oauthServer->issueAuthorizationCode($client, $user, $redirectUri, $scopes, $codeChallenge, $codeChallengeMethod);

			return $this->noStoreJson([
				'code' => $code,
				'redirect_uri' => $redirectUri,
				'state' => is_string($data['state'] ?? null) ? $data['state'] : null,
			]);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => 'invalid_request', 'error_description' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/api/oauth/token', name: 'api_oauth_token', methods: ['POST'])]
	public function token(Request $request): JsonResponse
	{
		$data = str_contains((string) $request->headers->get('Content-Type'), 'application/json')
			? $request->toArray()
			: $request->request->all();

		$grantType = is_string($data['grant_type'] ?? null) ? $data['grant_type'] : '';
		$clientId = is_string($data['client_id'] ?? null) ? $data['client_id'] : '';
		$clientSecret = is_string($data['client_secret'] ?? null) ? $data['client_secret'] : null;

		try {
			return match ($grantType) {
				'authorization_code' => $this->noStoreJson($this->oauthServer->exchangeAuthorizationCode(
					$clientId,
					is_string($data['code'] ?? null) ? $data['code'] : '',
					is_string($data['redirect_uri'] ?? null) ? $data['redirect_uri'] : '',
					is_string($data['code_verifier'] ?? null) ? $data['code_verifier'] : '',
					$clientSecret,
				)),
				'refresh_token' => $this->noStoreJson($this->oauthServer->refreshAccessToken(
					$clientId,
					is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : '',
					$clientSecret,
				)),
				default => $this->noStoreJson(['error' => 'unsupported_grant_type'], Response::HTTP_BAD_REQUEST),
			};
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => 'invalid_grant', 'error_description' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/api/oauth/revoke', name: 'api_oauth_revoke', methods: ['POST'])]
	public function revoke(Request $request): JsonResponse
	{
		$data = str_contains((string) $request->headers->get('Content-Type'), 'application/json')
			? $request->toArray()
			: $request->request->all();
		$token = is_string($data['token'] ?? null) ? $data['token'] : '';
		$this->oauthServer->revokeToken($token);

		return $this->noStoreJson(['revoked' => true]);
	}

	/** @param array<string, mixed> $payload */
	private function noStoreJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($payload, $status);
		$response->headers->set('Cache-Control', 'no-store');
		$response->headers->set('Pragma', 'no-cache');

		return $response;
	}
}
