<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Controller;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\ControlPlane\Enrollment\EnrollmentService;
use iikiti\CMS\ControlPlane\Plugin\ControlPlanePluginPolicyService;
use iikiti\CMS\ControlPlane\Transport\RuntimeHttpClient;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Global Admin API for managing enrolled Remote Site Runtimes.
 * All endpoints enforce `control_plane` role, MFA gate, and `no-store` caching;
 * mutations additionally require Global Admin + Sudo Mode.
 */
#[Route('/api/admin/control-plane')]
final class ControlPlaneAdminController extends AbstractController
{
	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EnrollmentService $enrollmentService,
		private readonly ControlPlanePluginPolicyService $pluginPolicyService,
		private readonly RuntimeHttpClient $runtimeHttpClient,
		private readonly ControlPlaneSigningKeyring $signingKeyring,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly SudoModeGuard $sudoModeGuard,
	) {
	}

	#[Route('/runtimes', name: 'api_admin_cp_runtimes_list', methods: ['GET'])]
	public function listRuntimes(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$table = $this->tableNames->resolve('cp_site_runtimes');
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, site_uuid, runtime_uuid, base_url, status, plugin_policy_mode, iikiti_version, schema_version, last_heartbeat_at, last_settings_version, last_plugins_hash, created_at, updated_at FROM %s ORDER BY id ASC',
				$table,
			),
		);

		return $this->noStoreJson(['runtimes' => $rows]);
	}

	#[Route('/sites/{siteId}/enroll-token', name: 'api_admin_cp_enroll_token', methods: ['POST'])]
	public function createEnrollToken(int $siteId): JsonResponse
	{
		$user = $this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();

		$rawUserId = $user->getId();
		$userId = null !== $rawUserId ? (int) $rawUserId : null;
		$result = $this->enrollmentService->createEnrollmentToken($siteId, $userId);

		return $this->noStoreJson($result, Response::HTTP_CREATED);
	}

	#[Route('/runtimes/{id}/revoke', name: 'api_admin_cp_runtime_revoke', methods: ['POST'])]
	public function revokeRuntime(int $id): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();
		$this->enrollmentService->revokeRuntime($id);

		return $this->noStoreJson(['status' => 'revoked', 'runtimeId' => $id]);
	}

	#[Route('/sites/{siteId}/plugins', name: 'api_admin_cp_site_plugins', methods: ['PUT'])]
	public function setSitePlugins(int $siteId, Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();

		$data = json_decode($request->getContent(), true);
		$rawPolicies = is_array($data['policies'] ?? null) ? $data['policies'] : [];
		$policies = [];
		foreach ($rawPolicies as $entry) {
			if (!is_array($entry) || !is_string($entry['pluginSlug'] ?? null) || !is_string($entry['desiredState'] ?? null)) {
				continue;
			}
			$policies[] = [
				'pluginSlug' => $entry['pluginSlug'],
				'desiredState' => $entry['desiredState'],
				'pinnedVersion' => isset($entry['pinnedVersion']) && is_string($entry['pinnedVersion']) ? $entry['pinnedVersion'] : null,
				'configOverride' => isset($entry['configOverride']) && is_array($entry['configOverride']) ? $entry['configOverride'] : null,
			];
		}
		$queued = $this->pluginPolicyService->setSitePolicies($siteId, $policies);

		return $this->noStoreJson(['status' => 'queued', 'runtimesQueued' => $queued]);
	}

	#[Route('/runtimes/{id}/telemetry', name: 'api_admin_cp_runtime_telemetry', methods: ['GET'])]
	public function getRuntimeTelemetry(int $id, Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$section = $request->query->getString('section', 'health');
		$endpoint = match ($section) {
			'health' => '/_cp/runtime/health',
			'plugins' => '/_cp/runtime/plugins',
			'audit' => '/_cp/runtime/audit-summary',
			default => null,
		};
		if (null === $endpoint) {
			return $this->noStoreJson(['error' => 'Unsupported telemetry section.'], Response::HTTP_BAD_REQUEST);
		}

		$table = $this->tableNames->resolve('cp_site_runtimes');
		$runtime = $this->connection->fetchAssociative(
			sprintf("SELECT runtime_uuid, base_url FROM %s WHERE id = :id AND status != 'revoked'", $table),
			['id' => $id],
		);
		if (!is_array($runtime)) {
			return $this->noStoreJson(['error' => 'Runtime not found or revoked.'], Response::HTTP_NOT_FOUND);
		}

		$result = $this->runtimeHttpClient->sendSignedWithKeyring(
			'GET',
			rtrim((string) $runtime['base_url'], '/').$endpoint,
			'control_plane',
			(string) $runtime['runtime_uuid'],
			$this->signingKeyring,
		);

		return $this->noStoreJson(
			$result['json'] ?? ['status' => $result['status']],
			$result['status'] >= 200 && $result['status'] < 300 ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY,
		);
	}

	private function requireGlobalAdmin(): User
	{
		if (!$this->runtimeMode->isControlPlane()) {
			throw new NotFoundHttpException('Control Plane API is disabled on this deployment role.');
		}
		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser() || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Global administrator privileges with completed MFA are required.');
		}

		return $user;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function noStoreJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($payload, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
