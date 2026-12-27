<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Model\ExternalResolvedTarget;
use iikiti\CMS\Plugin\External\Model\ExternalSourceConfig;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\External\Model\ExternalUpdateInfo;
use iikiti\CMS\Plugin\PluginPackage;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Pluggable SPI for installing and updating plugins from external sources
 * outside the iikiti store (e.g. Git repositories, direct ZIP uploads).
 */
#[AutoconfigureTag('iikiti.plugin_external_source_provider')]
interface ExternalPluginSourceProviderInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function supportsUpdateChecking(): bool;

	/**
	 * @param array<string, mixed> $rawConfig
	 *
	 * @throws PluginException
	 */
	public function validateConfig(array $rawConfig): ExternalSourceConfig;

	/**
	 * @throws PluginException
	 */
	public function resolveTarget(
		ExternalSourceConfig $config,
		?string $currentVersion,
		?string $currentCommitSha,
		?string $requestedRef,
		?ExternalSourceCredentials $credentials,
	): ExternalResolvedTarget;

	/**
	 * @throws PluginException
	 */
	public function fetchPackage(
		ExternalSourceConfig $config,
		ExternalResolvedTarget $target,
		?ExternalSourceCredentials $credentials,
	): PluginPackage;

	/**
	 * @throws PluginException
	 */
	public function checkForUpdate(
		ExternalSourceConfig $config,
		string $currentVersion,
		?string $currentCommitSha,
		?ExternalSourceCredentials $credentials,
	): ?ExternalUpdateInfo;
}
