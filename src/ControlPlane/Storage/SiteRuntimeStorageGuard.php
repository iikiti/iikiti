<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Storage;

use iikiti\CMS\Runtime\RuntimeModeContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Boot/health validator checking that a Remote Site Runtime has an isolated,
 * non-public storage directory (checked via `realpath()`) or external
 * object-storage driver configured.
 */
final readonly class SiteRuntimeStorageGuard
{
	public function __construct(
		private RuntimeModeContext $runtimeMode,
		#[Autowire('%asset_storage_driver%')]
		private string $storageDriver,
		#[Autowire('%digital_asset_storage_dir%')]
		private string $storageDirectory,
		#[Autowire('%kernel.project_dir%')]
		private string $projectDir,
	) {
	}

	/**
	 * @return array{ok: bool, driver: string, warnings: list<string>}
	 */
	public function check(): array
	{
		$warnings = [];
		$driver = strtolower(trim($this->storageDriver));

		if ($this->runtimeMode->isSiteRuntime() && 'local' === $driver) {
			$rawPublicDir = rtrim($this->projectDir, '/').'/public';
			$resolvedPublicReal = realpath($rawPublicDir);
			$resolvedPublic = false !== $resolvedPublicReal ? $resolvedPublicReal : $rawPublicDir;
			$resolvedDirReal = realpath($this->storageDirectory);
			$resolvedDir = false !== $resolvedDirReal ? $resolvedDirReal : rtrim($this->storageDirectory, '/');

			if ($resolvedDir === $resolvedPublic || str_starts_with($resolvedDir, $resolvedPublic.'/')) {
				$warnings[] = 'Local digital asset storage directory must be outside public/.';
			}
			if (is_dir($resolvedDir)) {
				$perms = fileperms($resolvedDir);
				if (false !== $perms && 0 !== ($perms & 0o077)) {
					$warnings[] = 'Local digital asset storage directory is group- or world-accessible; recommend chmod 0700.';
				}
			}
		}

		return [
			'ok' => [] === $warnings,
			'driver' => $driver,
			'warnings' => $warnings,
		];
	}
}
