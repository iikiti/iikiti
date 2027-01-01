<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Controller;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Auth\FederatedSsoService;
use iikiti\CMS\ControlPlane\Enrollment\EnrollmentService;
use iikiti\CMS\ControlPlane\Security\ControlPlanePrincipal;
use iikiti\CMS\ControlPlane\Settings\SiteSettingsProjectionBuilder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Settings\Schema\RuntimeVisibility;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Settings\SettingsSchemaRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Control Plane internal endpoints consumed by Remote Site Runtimes.
 * Authenticated via `control_plane_m2m` Ed25519 firewall (except `/enroll`,
 * which consumes a single-use enrollment token).
 */
#[Route('/_cp/control-plane')]
final class ControlPlaneInternalController extends AbstractController
{
	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EnrollmentService $enrollmentService,
		private readonly FederatedSsoService $ssoService,
		private readonly SiteSettingsProjectionBuilder $projectionBuilder,
		private readonly ?SettingsSchemaRegistry $schemaRegistry = null,
		private readonly ?SettingsManager $settingsManager = null,
	) {
	}

	#[Route('/enroll', name: 'cp_internal_enroll', methods: ['POST'])]
	public function enroll(Request $request): JsonResponse
	{
		$this->assertControlPlane();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$result = $this->enrollmentService->completeEnrollment(
				(string) ($data['token'] ?? ''),
				(string) ($data['baseUrl'] ?? ''),
				(string) ($data['ed25519PublicKey'] ?? ''),
				(string) ($data['x25519PublicKey'] ?? ''),
				is_string($data['iikitiVersion'] ?? null) ? $data['iikitiVersion'] : null,
				is_string($data['schemaVersion'] ?? null) ? $data['schemaVersion'] : null,
			);

			return $this->noStoreJson($result, Response::HTTP_CREATED);
		} catch (\InvalidArgumentException|\RuntimeException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\Throwable) {
			return $this->noStoreJson(['error' => 'Enrollment could not be completed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		}
	}

	#[Route('/runtime/heartbeat', name: 'cp_internal_heartbeat', methods: ['POST'])]
	public function heartbeat(Request $request): JsonResponse
	{
		$this->assertControlPlane();
		$principal = $this->getUser();
		if (!$principal instanceof ControlPlanePrincipal || null === $principal->getRuntimeUuid()) {
			return $this->noStoreJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}

		$data = json_decode($request->getContent(), true);
		$nowSql = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');

		// Do not allow draining/suspended runtimes to self-promote back to active via heartbeat.
		$this->connection->executeStatement(
			sprintf(
				<<<'SQL'
					UPDATE %s SET
						last_heartbeat_at = :now,
						updated_at = :now,
						iikiti_version = :iikitiVersion,
						schema_version = :schemaVersion,
						last_plugins_hash = :pluginsHash,
						status = CASE WHEN status IN ('pending', 'degraded') THEN 'active' ELSE status END
					WHERE runtime_uuid = :uuid AND status != 'revoked'
					SQL,
				$runtimesTable,
			),
			[
				'now' => $nowSql,
				'iikitiVersion' => is_array($data) && is_string($data['iikitiVersion'] ?? null) ? $data['iikitiVersion'] : null,
				'schemaVersion' => is_array($data) && is_string($data['schemaVersion'] ?? null) ? $data['schemaVersion'] : null,
				'pluginsHash' => is_array($data) && is_string($data['pluginsHash'] ?? null) ? $data['pluginsHash'] : null,
				'uuid' => $principal->getRuntimeUuid(),
			],
		);

		return $this->noStoreJson(['status' => 'ok', 'timestamp' => $nowSql]);
	}

	#[Route('/runtime/settings-projection', name: 'cp_internal_settings_projection', methods: ['GET'])]
	public function settingsProjection(): JsonResponse
	{
		$this->assertControlPlane();
		$principal = $this->getUser();
		if (!$principal instanceof ControlPlanePrincipal || null === $principal->getRuntimeUuid()) {
			return $this->noStoreJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}

		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$runtime = $this->connection->fetchAssociative(
			sprintf('SELECT id, x25519_public_key, last_settings_version FROM %s WHERE runtime_uuid = :uuid', $runtimesTable),
			['uuid' => $principal->getRuntimeUuid()],
		);
		if (!is_array($runtime)) {
			return $this->noStoreJson(['error' => 'Runtime not found.'], Response::HTTP_NOT_FOUND);
		}

		$appValues = $this->loadProjectableApplicationValues();
		$x25519Pk = is_string($runtime['x25519_public_key'] ?? null) ? $runtime['x25519_public_key'] : null;
		$version = ((int) $runtime['last_settings_version']) + 1;
		$namespaces = $this->projectionBuilder->buildProjection($version, $appValues, $x25519Pk);

		$this->connection->update($runtimesTable, [
			'last_settings_version' => $version,
			'updated_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
		], ['id' => (int) $runtime['id']]);

		return $this->noStoreJson([
			'projectionVersion' => $version,
			'namespaces' => $namespaces,
		]);
	}

	#[Route('/sso/exchange', name: 'cp_internal_sso_exchange', methods: ['POST'])]
	public function ssoExchange(Request $request): JsonResponse
	{
		$this->assertControlPlane();
		$principal = $this->getUser();
		if (!$principal instanceof ControlPlanePrincipal || null === $principal->getRuntimeUuid()) {
			return $this->noStoreJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$result = $this->ssoService->exchangeHandoffCode(
				(string) ($data['code'] ?? ''),
				$principal->getRuntimeUuid(),
				(string) ($data['state'] ?? ''),
			);

			return $this->noStoreJson($result);
		} catch (\InvalidArgumentException|\RuntimeException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
		} catch (\Throwable) {
			return $this->noStoreJson(['error' => 'SSO handoff exchange failed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function loadProjectableApplicationValues(): array
	{
		if (null === $this->schemaRegistry || null === $this->settingsManager) {
			return [];
		}

		$values = [];
		foreach ($this->schemaRegistry->all() as $schema) {
			if (RuntimeVisibility::None === $schema->runtimeVisibility || !$schema->supportsScope(SettingsScope::Application)) {
				continue;
			}
			$read = $this->settingsManager->read(SettingsScope::Application, 0, $schema->namespace);
			if (is_array($read) && is_array($read['values'] ?? null)) {
				$values[$schema->namespace] = $read['values'];
			}
		}

		return $values;
	}

	private function assertControlPlane(): void
	{
		if (!$this->runtimeMode->isControlPlane()) {
			throw new NotFoundHttpException('Control Plane internal endpoint is disabled on this deployment role.');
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
