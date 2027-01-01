<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Security\ApiConnection;
use iikiti\CMS\Security\ApiConnection\AbilityRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * CRUD API for managing custom scoped API and MCP connections with granular
 * ability grants, site restrictions, IP allowlists, and Sudo-gated abilities.
 */
#[Route('/api/admin/connections', name: 'api_admin_connections_')]
final class ApiConnectionController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AbilityRegistry $abilityRegistry,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SudoModeGuard $sudoModeGuard,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/abilities', name: 'abilities', methods: ['GET'])]
	public function abilities(): JsonResponse
	{
		$this->requireUser();

		return $this->json([
			'abilities' => $this->abilityRegistry->all(),
			'presets' => $this->abilityRegistry->presets(),
		]);
	}

	#[Route('', name: 'list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$user = $this->requireUser();
		$repo = $this->entityManager->getRepository(ApiConnection::class);
		$connections = $this->siteAccessPolicy->isGlobalAdmin($user) ?
			$repo->findBy([], ['createdAt' => 'DESC']) :
			$repo->findBy(['ownerUserId' => (int) $user->getId()], ['createdAt' => 'DESC']);

		$items = array_map(static fn (ApiConnection $c): array => $c->toPublicArray(), $connections);

		return $this->json(['items' => $items, 'total' => count($items)]);
	}

	#[Route('', name: 'create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$data = $request->toArray();

		$name = trim((string) ($data['name'] ?? ''));
		if ('' === $name || mb_strlen($name) > 120) {
			return $this->json(['error' => 'Connection name must be between 1 and 120 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$channel = is_string($data['channel'] ?? null) ? strtolower(trim($data['channel'])) : ApiConnection::CHANNEL_BOTH;
		if (!in_array($channel, [ApiConnection::CHANNEL_API, ApiConnection::CHANNEL_MCP, ApiConnection::CHANNEL_BOTH], true)) {
			return $this->json(['error' => 'Channel must be api, mcp, or both.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$abilities = $this->normalizeStringList($data['abilities'] ?? []);
		$preset = is_string($data['preset'] ?? null) ? trim($data['preset']) : '';
		if ('' !== $preset) {
			$presets = $this->abilityRegistry->presets();
			if (!isset($presets[$preset])) {
				return $this->json(['error' => sprintf('Unknown ability preset "%s".', $preset)], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$abilities = array_values(array_unique(array_merge($abilities, $presets[$preset])));
		}
		if ([] === $abilities) {
			return $this->json(['error' => 'At least one ability or preset is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$deniedAbilities = $this->normalizeStringList($data['deniedAbilities'] ?? []);
		$sudoAbilities = $this->abilityRegistry->extractSudoAbilities($abilities);
		if ([] !== $sudoAbilities) {
			// Authorizing sudo-flagged abilities ALWAYS requires interactive Sudo Mode (null = no bypass).
			$this->sudoModeGuard->requireRecentAuthentication(null);
		}

		$siteScope = is_string($data['siteScope'] ?? null) ? strtolower(trim($data['siteScope'])) : ApiConnection::SITE_SCOPE_ALL;
		$allowedSiteIds = isset($data['allowedSiteIds']) && is_array($data['allowedSiteIds']) ?
			array_values(array_unique(array_map('intval', $data['allowedSiteIds']))) :
			[];
		if (ApiConnection::SITE_SCOPE_SPECIFIC === $siteScope && [] === $allowedSiteIds) {
			return $this->json(['error' => 'allowedSiteIds is required when siteScope is specific.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$ipAllowlist = $this->normalizeStringList($data['ipAllowlist'] ?? []);
		$expiresAt = $this->parseExpiresAt($data['expiresAt'] ?? null);
		$rateLimit = isset($data['rateLimitPerMinute']) && is_numeric($data['rateLimitPerMinute']) ?
			max(1, (int) $data['rateLimitPerMinute']) :
			null;

		$actorId = (int) ($user->getId() ?? 0);
		[$rawToken, $prefix, $hash] = $this->generateToken($channel);

		$connection = new ApiConnection(
			uuid: Uuid::v4()->toRfc4122(),
			name: $name,
			ownerUserId: $actorId,
			createdByUserId: $actorId,
			channel: $channel,
			tokenPrefix: $prefix,
			tokenHash: $hash,
			abilities: $abilities,
			deniedAbilities: $deniedAbilities,
			grantedSudoAbilities: $sudoAbilities,
			siteScope: $siteScope,
			allowedSiteIds: $allowedSiteIds,
			ipAllowlist: $ipAllowlist,
			expiresAt: $expiresAt,
			description: is_string($data['description'] ?? null) ? $data['description'] : null,
			rateLimitPerMinute: $rateLimit,
		);

		$this->entityManager->persist($connection);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Created %s connection "%s"', $channel, $name),
			'api_connection_created',
			'api_connection',
			$connection->getId(),
			details: [
				'channel' => $channel,
				'abilities' => $abilities,
				'sudoAbilities' => $sudoAbilities,
				'siteScope' => $siteScope,
			],
		);

		$payload = $connection->toPublicArray();
		$payload['token'] = $rawToken;

		return $this->json($payload, Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function show(int $id): JsonResponse
	{
		$connection = $this->findAuthorized($id);

		return $this->json($connection->toPublicArray());
	}

	#[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$connection = $this->findAuthorized($id);
		$data = $request->toArray();

		if (array_key_exists('name', $data) && is_string($data['name']) && '' !== trim($data['name'])) {
			$connection->setName($data['name']);
		}
		if (array_key_exists('description', $data)) {
			$connection->setDescription(is_string($data['description']) ? $data['description'] : null);
		}
		if (array_key_exists('channel', $data) && is_string($data['channel'])) {
			$connection->setChannel(strtolower(trim($data['channel'])));
		}
		if (array_key_exists('abilities', $data)) {
			$abilities = $this->normalizeStringList($data['abilities']);
			$newSudo = $this->abilityRegistry->extractSudoAbilities($abilities);
			$addedSudo = array_diff($newSudo, $connection->getGrantedSudoAbilities());
			if ([] !== $addedSudo) {
				$this->sudoModeGuard->requireRecentAuthentication(null);
			}
			$connection->setAbilities($abilities);
			$connection->setGrantedSudoAbilities($newSudo);
		}
		if (array_key_exists('deniedAbilities', $data)) {
			$connection->setDeniedAbilities($this->normalizeStringList($data['deniedAbilities']));
		}
		if (array_key_exists('siteScope', $data) || array_key_exists('allowedSiteIds', $data)) {
			$scope = is_string($data['siteScope'] ?? null) ? strtolower(trim($data['siteScope'])) : $connection->getSiteScope();
			$siteIds = isset($data['allowedSiteIds']) && is_array($data['allowedSiteIds']) ?
				array_values(array_unique(array_map('intval', $data['allowedSiteIds']))) :
				$connection->getAllowedSiteIds();
			$connection->setSiteRestriction($scope, $siteIds);
		}
		if (array_key_exists('ipAllowlist', $data)) {
			$connection->setIpAllowlist($this->normalizeStringList($data['ipAllowlist']));
		}
		if (array_key_exists('rateLimitPerMinute', $data)) {
			$connection->setRateLimitPerMinute(is_numeric($data['rateLimitPerMinute']) ? max(1, (int) $data['rateLimitPerMinute']) : null);
		}
		if (array_key_exists('expiresAt', $data)) {
			$connection->setExpiresAt($this->parseExpiresAt($data['expiresAt']));
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Updated API connection #%d ("%s")', $id, $connection->getName()),
			'api_connection_updated',
			'api_connection',
			$id,
		);

		return $this->json($connection->toPublicArray());
	}

	#[Route('/{id}/rotate', name: 'rotate', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function rotate(int $id): JsonResponse
	{
		$connection = $this->findAuthorized($id);
		[$rawToken, $prefix, $hash] = $this->generateToken($connection->getChannel());
		$connection->rotateToken($prefix, $hash);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Rotated token for API connection #%d ("%s")', $id, $connection->getName()),
			'api_connection_rotated',
			'api_connection',
			$id,
		);

		$payload = $connection->toPublicArray();
		$payload['token'] = $rawToken;

		return $this->json($payload);
	}

	#[Route('/{id}', name: 'revoke', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function revoke(int $id): JsonResponse
	{
		$connection = $this->findAuthorized($id);
		$connection->revoke();
		$this->entityManager->flush();

		$this->auditRecorder->record(
			sprintf('Revoked API connection #%d ("%s")', $id, $connection->getName()),
			'api_connection_revoked',
			'api_connection',
			$id,
		);

		return $this->json(['revoked' => true, 'id' => $id]);
	}

	/** @return array{0: string, 1: string, 2: string} */
	private function generateToken(string $channel): array
	{
		$prefix = ApiConnection::CHANNEL_MCP === $channel ? ApiConnection::PREFIX_MCP : ApiConnection::PREFIX_API;
		$raw = $prefix.bin2hex(random_bytes(24));

		return [$raw, substr($raw, 0, strlen($prefix) + 8), hash('sha256', $raw)];
	}

	private function findAuthorized(int $id): ApiConnection
	{
		$user = $this->requireUser();
		$connection = $this->entityManager->getRepository(ApiConnection::class)->find($id);
		if (!$connection instanceof ApiConnection) {
			throw $this->createNotFoundException(sprintf('API connection #%d not found.', $id));
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && $connection->getOwnerUserId() !== (int) $user->getId()) {
			throw $this->createAccessDeniedException('Forbidden.');
		}

		return $connection;
	}

	private function requireUser(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			throw $this->createAccessDeniedException('Authentication required.');
		}

		return $user;
	}

	/** @return list<string> */
	private function normalizeStringList(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return array_values(array_unique($out));
	}

	private function parseExpiresAt(mixed $raw): ?\DateTimeImmutable
	{
		if (null === $raw || '' === $raw) {
			return null;
		}
		if (!is_string($raw)) {
			throw new \InvalidArgumentException('expiresAt must be an ISO-8601 timestamp string.');
		}

		return new \DateTimeImmutable($raw);
	}
}
