<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ControlPlane\Auth\FederatedSsoService;
use iikiti\CMS\ControlPlane\Plugin\RuntimePluginReconciler;
use iikiti\CMS\ControlPlane\Settings\ProjectedSettingsRepository;
use iikiti\CMS\ControlPlane\Storage\SiteRuntimeStorageGuard;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Maintenance\Mode\MaintenanceMode;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Site\SiteStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Remote Site Runtime internal endpoints consumed by the Control Plane over
 * the stateless `control_plane_m2m` Ed25519 firewall.
 */
#[Route('/_cp/runtime')]
final class SiteRuntimeInternalController extends AbstractController
{
	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly SiteRuntimeStorageGuard $storageGuard,
		private readonly RuntimePluginReconciler $pluginReconciler,
		private readonly ProjectedSettingsRepository $projectedSettings,
		private readonly FederatedSsoService $ssoService,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ?UserRepository $userRepository = null,
		private readonly ?EntityManagerInterface $entityManager = null,
		private readonly ?SiteRepository $siteRepository = null,
		private readonly ?MaintenanceStateStore $maintenanceStateStore = null,
	) {
	}

	#[Route('/health', name: 'runtime_internal_health', methods: ['GET'])]
	public function health(): JsonResponse
	{
		$this->assertSiteRuntime();
		$storage = $this->storageGuard->check();

		return $this->noStoreJson([
			'status' => $storage['ok'] ? 'healthy' : 'degraded',
			'role' => $this->runtimeMode->getRole()->value,
			'siteUuid' => $this->runtimeMode->getBoundSiteUuid(),
			'storage' => $storage,
			'pluginsHash' => $this->pluginReconciler->computeInstalledPluginsHash(),
		]);
	}

	#[Route('/plugins', name: 'runtime_internal_plugins', methods: ['GET'])]
	public function plugins(): JsonResponse
	{
		$this->assertSiteRuntime();

		return $this->noStoreJson([
			'pluginsHash' => $this->pluginReconciler->computeInstalledPluginsHash(),
		]);
	}

	#[Route('/audit-summary', name: 'runtime_internal_audit_summary', methods: ['GET'])]
	public function auditSummary(): JsonResponse
	{
		$this->assertSiteRuntime();
		$auditTable = $this->tableNames->resolve('audit_log_entries');
		$since = new \DateTimeImmutable('-24 hours', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$count = (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s WHERE created_at >= :since', $auditTable),
			['since' => $since],
		);

		return $this->noStoreJson([
			'windowHours' => 24,
			'eventCount' => $count,
		]);
	}

	#[Route('/commands', name: 'runtime_internal_commands', methods: ['POST'])]
	public function commands(Request $request): JsonResponse
	{
		$this->assertSiteRuntime();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['commandId'] ?? null) || !is_string($data['commandType'] ?? null)) {
			return $this->noStoreJson(['error' => 'Malformed command payload.'], Response::HTTP_BAD_REQUEST);
		}

		$commandId = $data['commandId'];
		$commandType = $data['commandType'];
		$payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];

		return match ($commandType) {
			'sync_settings' => $this->handleSyncSettings($commandId, $payload),
			'reconcile_plugins' => $this->noStoreJson(
				$this->pluginReconciler->reconcile(
					$commandId,
					$this->normalizePolicies(is_array($payload['policies'] ?? null) ? $payload['policies'] : []),
				),
			),
			'revoke_user_sessions' => $this->handleRevokeUserSessions($commandId, $payload),
			'rotate_keys' => $this->handleRotateKeys($commandId, $payload),
			'set_site_status' => $this->handleSetSiteStatus($commandId, $payload),
			default => $this->noStoreJson(['error' => sprintf('Unsupported command type "%s".', $commandType)], Response::HTTP_UNPROCESSABLE_ENTITY),
		};
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function handleSyncSettings(string $commandId, array $payload): JsonResponse
	{
		if ($this->hasReceipt($commandId)) {
			return $this->noStoreJson(['applied' => false, 'status' => 'acked']);
		}

		$applied = $this->projectedSettings->applyProjection(
			(int) ($payload['projectionVersion'] ?? 0),
			is_array($payload['namespaces'] ?? null) ? $payload['namespaces'] : [],
		);
		$this->recordReceipt($commandId, 'sync_settings', 'acked');

		return $this->noStoreJson(['applied' => $applied, 'status' => 'acked']);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function handleRevokeUserSessions(string $commandId, array $payload): JsonResponse
	{
		if ($this->hasReceipt($commandId)) {
			return $this->noStoreJson(['revoked' => false, 'status' => 'acked']);
		}

		$userUuid = is_string($payload['userUuid'] ?? null) ? trim($payload['userUuid']) : '';
		$revoked = false;
		if ('' !== $userUuid && null !== $this->userRepository && null !== $this->entityManager) {
			$user = $this->userRepository->findOneBy(['uuid' => $userUuid]);
			if ($user instanceof User) {
				$this->ssoService->revokeLocalUserSessions($user);
				$this->entityManager->flush();
				$revoked = true;
			}
		}

		$this->recordReceipt($commandId, 'revoke_user_sessions', 'acked');

		return $this->noStoreJson(['revoked' => $revoked, 'status' => 'acked']);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function handleRotateKeys(string $commandId, array $payload): JsonResponse
	{
		if ($this->hasReceipt($commandId)) {
			return $this->noStoreJson(['rotated' => false, 'status' => 'acked']);
		}

		$keys = is_array($payload['controlPlanePublicKeys'] ?? null) ? $payload['controlPlanePublicKeys'] : [];
		if ([] !== $keys) {
			$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
			$this->connection->update($linkTable, [
				'control_plane_public_keys_json' => json_encode($keys, JSON_THROW_ON_ERROR),
			], ['id' => 1]);
		}

		$this->recordReceipt($commandId, 'rotate_keys', 'acked');

		return $this->noStoreJson(['rotated' => [] !== $keys, 'status' => 'acked']);
	}

	private function hasReceipt(string $commandId): bool
	{
		$table = $this->tableNames->resolve('runtime_command_receipts');

		return false !== $this->connection->fetchOne(
			sprintf('SELECT 1 FROM %s WHERE command_id = :id', $table),
			['id' => $commandId],
		);
	}

	private function recordReceipt(string $commandId, string $commandType, string $status): void
	{
		$table = $this->tableNames->resolve('runtime_command_receipts');
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->connection->executeStatement(
			sprintf('INSERT INTO %s (command_id, command_type, status, processed_at, expires_at) VALUES (:id, :type, :status, :now, :exp) ON CONFLICT (command_id) DO NOTHING', $table),
			[
				'id' => $commandId,
				'type' => $commandType,
				'status' => $status,
				'now' => $now->format('Y-m-d H:i:sP'),
				'exp' => $now->modify('+7 days')->format('Y-m-d H:i:sP'),
			],
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function handleSetSiteStatus(string $commandId, array $payload): JsonResponse
	{
		if ($this->hasReceipt($commandId)) {
			return $this->noStoreJson(['applied' => false, 'status' => 'acked']);
		}

		$rawStatus = is_string($payload['status'] ?? null) ? strtolower(trim($payload['status'])) : '';
		$status = SiteStatus::tryFrom($rawStatus);
		if (null === $status) {
			return $this->noStoreJson(['error' => 'Invalid site status.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$applied = false;
		if (null !== $this->siteRepository && null !== $this->entityManager) {
			$sites = $this->siteRepository->findAllWithProperties();
			if (1 === count($sites)) {
				$site = $sites[0];
				$site->setSiteStatus($status);
				if (null !== $this->maintenanceStateStore) {
					if (SiteStatus::Maintenance === $status) {
						$this->maintenanceStateStore->saveSitePolicy($site, new MaintenancePolicy(
							mode: MaintenanceMode::Maintenance,
							message: is_string($payload['message'] ?? null) ? $payload['message'] : 'This site is temporarily undergoing maintenance.',
							retryAfterSeconds: isset($payload['retryAfterSeconds']) && is_numeric($payload['retryAfterSeconds']) ? max(60, (int) $payload['retryAfterSeconds']) : 300,
						));
					} elseif (SiteStatus::Live === $status || SiteStatus::Disabled === $status) {
						$this->maintenanceStateStore->saveSitePolicy($site, new MaintenancePolicy(mode: MaintenanceMode::Normal));
					}
				}
				$this->entityManager->flush();
				$applied = true;
			}
		}

		$this->recordReceipt($commandId, 'set_site_status', 'acked');

		return $this->noStoreJson(['applied' => $applied, 'siteStatus' => $status->value, 'status' => 'acked']);
	}

	/**
	 * @param array<mixed> $rawPolicies
	 *
	 * @return list<array{pluginSlug: string, desiredState: string, pinnedVersion?: string|null}>
	 */
	private function normalizePolicies(array $rawPolicies): array
	{
		$normalized = [];
		foreach ($rawPolicies as $entry) {
			if (!is_array($entry) || !is_string($entry['pluginSlug'] ?? null) || !is_string($entry['desiredState'] ?? null)) {
				continue;
			}
			$normalized[] = [
				'pluginSlug' => $entry['pluginSlug'],
				'desiredState' => $entry['desiredState'],
				'pinnedVersion' => isset($entry['pinnedVersion']) && is_string($entry['pinnedVersion']) ? $entry['pinnedVersion'] : null,
			];
		}

		return $normalized;
	}

	private function assertSiteRuntime(): void
	{
		if (!$this->runtimeMode->isSiteRuntime()) {
			throw new NotFoundHttpException('Site Runtime internal endpoint is disabled on this deployment role.');
		}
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
