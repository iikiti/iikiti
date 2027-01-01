<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Provisioner;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Modular SPI for provisioning isolated Remote Site Runtimes.
 *
 * Core ships {@see ManualSiteRuntimeProvisioner}; infrastructure automation
 * (Docker, Kubernetes, Terraform, cloud VMs/DBs) should ship as separate
 * provider plugins implementing this interface.
 */
#[AutoconfigureTag('iikiti.control_plane.provisioner')]
interface SiteRuntimeProvisionerInterface
{
	public function getSlug(): string;

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array{status: string, instructions: string, metadata: array<string, mixed>}
	 */
	public function provision(int $siteId, string $siteUuid, string $baseUrl, array $options = []): array;

	/**
	 * @return array{status: string}
	 */
	public function deprovision(string $runtimeUuid): array;

	/**
	 * @return array{status: string, metadata?: array<string, mixed>}
	 */
	public function getStatus(string $runtimeUuid): array;
}
