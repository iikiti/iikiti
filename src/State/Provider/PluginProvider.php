<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\PluginInfo;
use iikiti\CMS\Plugin\PluginCategoryMatcher;
use iikiti\CMS\Plugin\PluginCategoryOverlap;
use iikiti\CMS\Plugin\PluginInstallInfo;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Provides plugin data for the admin API.
 *
 * @implements ProviderInterface<PluginInfo>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class PluginProvider implements ProviderInterface
{
	public function __construct(
		private PluginManager $pluginManager,
		private PluginRegistry $pluginRegistry,
		private PluginCategoryMatcher $categoryMatcher = new PluginCategoryMatcher(),
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$installed = $this->pluginManager->getInstalled();
		$installedManifests = array_map(
			static fn (array $plugin): PluginManifest => $plugin['manifest'],
			$installed,
		);
		$slug = $uriVariables['slug'] ?? null;

		if (null !== $slug) {
			if (!isset($installed[$slug])) {
				throw new NotFoundHttpException(sprintf('Plugin "%s" is not installed.', $slug));
			}

			return $this->toPluginInfo($installed[$slug], $this->pluginManager->getActiveSiteIdsByPlugin([$slug])[$slug] ?? [], $installedManifests);
		}

		// Single pass over all sites, then reuse the map for every plugin.
		$activeByPlugin = $this->pluginManager->getActiveSiteIdsByPlugin();

		$plugins = [];
		foreach ($installed as $slug => $plugin) {
			$plugins[] = $this->toPluginInfo($plugin, $activeByPlugin[$slug] ?? [], $installedManifests);
		}

		return $plugins;
	}

	/**
	 * @param array{manifest: PluginManifest, path: string, installInfo: ?PluginInstallInfo, builtIn?: bool} $plugin
	 * @param list<string>                                                                                   $activeSiteIds
	 * @param array<string, PluginManifest>                                                                  $installedManifests
	 */
	private function toPluginInfo(array $plugin, array $activeSiteIds, array $installedManifests): PluginInfo
	{
		$manifest = $plugin['manifest'];
		$installInfo = $plugin['installInfo'];
		$builtIn = true === ($plugin['builtIn'] ?? false);
		$categoryWarnings = array_map(
			static fn (PluginCategoryOverlap $overlap): array => $overlap->toArray(),
			$this->categoryMatcher->findSecondaryOverlaps($manifest, $installedManifests),
		);

		return new PluginInfo(
			slug: $manifest->slug,
			name: $manifest->name,
			version: $manifest->version,
			edition: $manifest->edition,
			source: $installInfo?->source->value ?? 'manual',
			state: $installInfo?->state->value ?? 'pending_review',
			installed: true,
			active: $this->pluginRegistry->has($manifest->slug),
			activeSites: $activeSiteIds,
			description: $manifest->description,
			capabilities: $manifest->capabilities,
			actions: $manifest->actions,
			actionConflicts: $manifest->actionConflicts,
			builtIn: $builtIn,
			required: $builtIn && PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode,
			removable: !$builtIn,
			activationMode: $manifest->activationMode,
			scope: $manifest->scope,
			kind: $manifest->kind,
			category: $manifest->getTopLevelCategory(),
			tags: $manifest->tags,
			privacy: $manifest->privacy,
			permissions: $manifest->permissions,
			outboundChannels: $manifest->outboundChannels,
			auditActions: $manifest->auditActions,
			dependencies: $manifest->dependencies,
			composerRequire: $manifest->composerRequire,
			npmRequire: $manifest->npmRequire,
			signedBy: $installInfo?->signedBy,
			installedAt: $installInfo?->installedAt,
			primaryCategory: $manifest->primaryCategory,
			secondaryCategories: $manifest->secondaryCategories,
			categoryWarnings: $categoryWarnings,
		);
	}
}
