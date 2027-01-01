<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Provisioner;

use iikiti\CMS\ControlPlane\Enrollment\EnrollmentService;

/**
 * Default core provisioner that generates a single-use enrollment token and
 * returns explicit `.env` + CLI instructions for an operator or CI pipeline.
 */
final readonly class ManualSiteRuntimeProvisioner implements SiteRuntimeProvisionerInterface
{
	public function __construct(
		private EnrollmentService $enrollmentService,
	) {
	}

	public function getSlug(): string
	{
		return 'manual';
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array{status: string, instructions: string, metadata: array<string, mixed>}
	 */
	public function provision(int $siteId, string $siteUuid, string $baseUrl, array $options = []): array
	{
		$token = $this->enrollmentService->createEnrollmentToken($siteId);
		$cpUrl = is_string($options['controlPlaneUrl'] ?? null) ? rtrim($options['controlPlaneUrl'], '/') : 'https://control-plane.example.com';

		$instructions = implode("\n", [
			'1. Provision an isolated PostgreSQL database and dedicated role for this site.',
			'2. Set in the Site Runtime `.env.local` (chmod 0600):',
			'   APPLICATION_ROLE=site_runtime',
			sprintf('   CONTROL_PLANE_SITE_UUID=%s', $token['siteUuid']),
			'   DATABASE_URL=postgresql://<site_user>:<site_pass>@<db_host>:5432/<site_db>',
			'3. Run migrations on the Site Runtime DB and enroll:',
			sprintf('   php bin/console doctrine:migrations:migrate --no-interaction'),
			sprintf('   php bin/console iikiti:runtime:enroll %s --token=%s --base-url=%s', $cpUrl, $token['token'], rtrim($baseUrl, '/')),
		]);

		return [
			'status' => 'awaiting_enrollment',
			'instructions' => $instructions,
			'metadata' => [
				'siteUuid' => $token['siteUuid'],
				'expiresAt' => $token['expiresAt'],
			],
		];
	}

	/**
	 * @return array{status: string}
	 */
	public function deprovision(string $runtimeUuid): array
	{
		return ['status' => 'manual_deprovision_required'];
	}

	/**
	 * @return array{status: string, metadata?: array<string, mixed>}
	 */
	public function getStatus(string $runtimeUuid): array
	{
		return ['status' => 'manual_tracking', 'metadata' => ['runtimeUuid' => $runtimeUuid]];
	}
}
