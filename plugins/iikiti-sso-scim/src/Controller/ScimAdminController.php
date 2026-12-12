<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Controller;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Entity\ScimResource;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;
use iikiti\Extension\SsoScim\Service\ScimClientAdminApi;
use iikiti\Extension\SsoScim\SsoScimBundle;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(SsoScimBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/scim/clients')]
final readonly class ScimAdminController
{
	public function __construct(
		private ScimClientAdminApi $adminApi,
		private ScimClientRepository $clients,
		private ScimResourceRepository $resources,
		private SudoModeGuard $sudoModeGuard,
		private Security $security,
	) {
	}

	#[Route('', name: 'api_admin_scim_clients_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$actor = $this->requireActor();
		$siteIdParam = $request->query->get('siteId');
		$siteId = null !== $siteIdParam && is_numeric($siteIdParam) ? (int) $siteIdParam : null;
		$list = $this->adminApi->listClients($actor, $siteId);

		return new JsonResponse([
			'clients' => array_map(static fn (ScimClient $c): array => $c->toSummaryArray(), $list),
		]);
	}

	#[Route('', name: 'api_admin_scim_clients_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$payload = $this->decodeJson($request);

		$result = $this->adminApi->createClient($actor, $payload);

		return new JsonResponse([
			'client' => $result['client']->toSummaryArray(),
			'token' => $result['plainToken'],
		], Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_scim_clients_update', methods: ['PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$client = $this->adminApi->getClientOr404($id);
		$payload = $this->decodeJson($request);

		$updated = $this->adminApi->updateClient($actor, $client, $payload);

		return new JsonResponse(['client' => $updated->toSummaryArray()]);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_scim_clients_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$client = $this->adminApi->getClientOr404($id);

		$this->adminApi->deleteClient($actor, $client);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	#[Route('/{id<\d+>}/rotate-token', name: 'api_admin_scim_clients_rotate_token', methods: ['POST'])]
	public function rotateToken(int $id, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$client = $this->adminApi->getClientOr404($id);
		$payload = '' !== trim($request->getContent()) ? $this->decodeJson($request) : [];

		$revokePrevious = (bool) ($payload['revokePrevious'] ?? false);
		$graceSeconds = isset($payload['graceSeconds']) && is_numeric($payload['graceSeconds']) ?
			(int) $payload['graceSeconds'] :
			86400;

		$result = $this->adminApi->rotateToken($actor, $client, $revokePrevious, $graceSeconds);

		return new JsonResponse([
			'client' => $result['client']->toSummaryArray(),
			'token' => $result['plainToken'],
		]);
	}

	#[Route('/{id<\d+>}/resources', name: 'api_admin_scim_clients_resources', methods: ['GET'])]
	public function resources(int $id, Request $request): JsonResponse
	{
		$actor = $this->requireActor();
		$client = $this->adminApi->getClientOr404($id);
		$type = $request->query->get('type');
		$items = $this->adminApi->listResources($actor, $client, \is_string($type) ? $type : null);

		return new JsonResponse([
			'resources' => array_map(static fn (ScimResource $r): array => $r->toSummaryArray(), $items),
		]);
	}

	#[Route('/{id<\d+>}/group-mappings', name: 'api_admin_scim_clients_group_mappings', methods: ['PUT'])]
	public function groupMappings(int $id, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		$actor = $this->requireActor();
		$client = $this->adminApi->getClientOr404($id);
		$payload = $this->decodeJson($request);

		$mappings = $payload['mappings'] ?? null;
		if (!\is_array($mappings)) {
			throw new BadRequestHttpException('Expected "mappings" array.');
		}

		/** @var list<array{externalId: string, userGroupId: int}> $mappings */
		$saved = $this->adminApi->setGroupMappings($actor, $client, $mappings);

		return new JsonResponse([
			'mappings' => array_map(static fn (ScimResource $r): array => $r->toSummaryArray(), $saved),
		]);
	}

	private function requireActor(): User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new AccessDeniedHttpException('Authenticated CMS user required.');
		}

		return $user;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Invalid JSON payload.');
		}
		if (!\is_array($decoded)) {
			throw new BadRequestHttpException('Expected JSON object.');
		}

		return $decoded;
	}
}
