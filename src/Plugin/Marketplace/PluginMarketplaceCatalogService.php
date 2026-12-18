<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Marketplace;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginStateException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\PluginCategoryMatcher;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginState;
use iikiti\CMS\Plugin\PluginValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Merges the remote store catalog (cached in `cache.plugin_marketplace`) with
 * locally installed and core-bundled plugins & themes so the Admin Marketplace
 * remains browsable even when the remote store is offline.
 */
final readonly class PluginMarketplaceCatalogService
{
	public function __construct(
		private PluginDownloader $downloader,
		private PluginManager $pluginManager,
		private PluginValidator $validator,
		#[Autowire(service: 'cache.plugin_marketplace')]
		private ?CacheInterface $cache = null,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
		#[Autowire('%iikiti.plugin.allow_non_approved%')]
		private bool $allowNonApproved = false,
		private PluginCategoryMatcher $categoryMatcher = new PluginCategoryMatcher(),
	) {
	}

	/**
	 * @param array{q?: string, kind?: string, category?: string, status?: string, page?: int, itemsPerPage?: int, storeUrl?: ?string} $filters
	 *
	 * @return array{items: list<array<string, mixed>>, meta: array<string, mixed>}
	 */
	public function getCatalog(array $filters = []): array
	{
		$q = strtolower(trim($filters['q'] ?? ''));
		$kind = strtolower(trim($filters['kind'] ?? 'all'));
		$category = strtolower(trim($filters['category'] ?? ''));
		$status = strtolower(trim($filters['status'] ?? 'all'));
		$page = max(1, $filters['page'] ?? 1);
		$itemsPerPage = min(100, max(1, $filters['itemsPerPage'] ?? 24));
		$storeUrl = isset($filters['storeUrl']) && '' !== trim($filters['storeUrl']) ?
			trim($filters['storeUrl']) :
			null;

		$storeOnline = true;
		$storeError = null;
		$remoteItems = [];
		$remoteCategories = [];

		try {
			$remote = $this->fetchRemoteCatalogCached($storeUrl);
			$remoteItems = $remote['items'];
			$remoteCategories = $remote['categories'];
		} catch (SecurityViolationException $exception) {
			throw $exception;
		} catch (PluginException $exception) {
			$storeOnline = false;
			$storeError = $exception->getMessage();
		}

		$merged = $this->mergeWithInstalled($remoteItems);
		$categories = $this->collectCategories($merged, $remoteCategories);

		$matcher = $this->categoryMatcher;
		$filtered = array_values(array_filter(
			$merged,
			static function (array $item) use ($q, $kind, $category, $status, $matcher): bool {
				if ('all' !== $kind && '' !== $kind && $item['kind'] !== $kind) {
					return false;
				}
				if ('' !== $category) {
					$matchesCategory = $item['category'] === $category ||
						$matcher->matches((string) ($item['primaryCategory'] ?? ''), $category, true);
					if (!$matchesCategory && is_array($item['secondaryCategories'] ?? null)) {
						foreach ($item['secondaryCategories'] as $sec) {
							if (is_string($sec) && $matcher->matches($sec, $category, true)) {
								$matchesCategory = true;
								break;
							}
						}
					}
					if (!$matchesCategory) {
						return false;
					}
				}
				if ('installed' === $status && true !== $item['installed']) {
					return false;
				}
				if ('available' === $status && true === $item['installed']) {
					return false;
				}
				if ('updates' === $status && true !== $item['updateAvailable']) {
					return false;
				}
				if ('' !== $q) {
					$haystack = strtolower(implode(' ', [
						(string) $item['slug'],
						(string) $item['name'],
						(string) $item['description'],
						(string) $item['category'],
						(string) ($item['primaryCategory'] ?? ''),
						implode(' ', is_array($item['secondaryCategories'] ?? null) ? $item['secondaryCategories'] : []),
						implode(' ', is_array($item['tags']) ? $item['tags'] : []),
					]));
					if (!str_contains($haystack, $q)) {
						return false;
					}
				}

				return true;
			},
		));

		usort($filtered, static function (array $a, array $b): int {
			if ($a['updateAvailable'] !== $b['updateAvailable']) {
				return true === $a['updateAvailable'] ? -1 : 1;
			}

			return strcasecmp((string) $a['name'], (string) $b['name']);
		});

		$total = count($filtered);
		$offset = ($page - 1) * $itemsPerPage;
		$pagedItems = array_slice($filtered, $offset, $itemsPerPage);

		return [
			'items' => $pagedItems,
			'meta' => [
				'total' => $total,
				'page' => $page,
				'itemsPerPage' => $itemsPerPage,
				'storeOnline' => $storeOnline,
				'storeUrl' => $storeUrl ?? $this->downloader->getStoreUrl(),
				'storeError' => $storeError,
				'environment' => $this->environment,
				'allowNonApproved' => $this->allowNonApproved,
				'categories' => $categories,
			],
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getItem(string $slug, ?string $storeUrl = null): ?array
	{
		$remoteItems = [];
		try {
			$remoteItems = $this->fetchRemoteCatalogCached($storeUrl)['items'];
		} catch (PluginException) {
			// Offline fallback: resolve from installed/bundled plugins.
		}

		foreach ($this->mergeWithInstalled($remoteItems) as $item) {
			if ($item['slug'] === $slug) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * @return array{items: list<array<string, mixed>>, total: int, categories: list<string>}
	 */
	private function fetchRemoteCatalogCached(?string $storeUrl): array
	{
		$normalizedStore = null !== $storeUrl ? rtrim($storeUrl, '/') : $this->downloader->getStoreUrl();
		$cacheKey = 'plugin_marketplace_catalog_'.hash('sha256', $normalizedStore);

		if (null === $this->cache) {
			return $this->downloader->fetchCatalog(['per_page' => 200], $storeUrl);
		}

		/** @var array{items: list<array<string, mixed>>, total: int, categories: list<string>} */
		return $this->cache->get($cacheKey, function (ItemInterface $item) use ($storeUrl): array {
			$item->expiresAfter(300);

			return $this->downloader->fetchCatalog(['per_page' => 200], $storeUrl);
		});
	}

	/**
	 * @param list<array<string, mixed>> $remoteItems
	 *
	 * @return list<array<string, mixed>>
	 */
	private function mergeWithInstalled(array $remoteItems): array
	{
		$installed = $this->pluginManager->getInstalled();
		$activeByPlugin = $this->pluginManager->getActiveSiteIdsByPlugin();
		$installedByPrimary = [];
		foreach ($installed as $installedSlug => $installedEntry) {
			$primary = $installedEntry['manifest']->primaryCategory;
			if ('' !== $primary && !isset($installedByPrimary[$primary])) {
				$installedByPrimary[$primary] = [
					'slug' => $installedSlug,
					'name' => $installedEntry['manifest']->name,
				];
			}
		}
		$bySlug = [];

		foreach ($remoteItems as $remote) {
			$slug = (string) $remote['slug'];
			$state = PluginState::fromStore((string) ($remote['state'] ?? 'published'));
			[$canInstall, $blockReason] = $this->evaluateInstallability($state, false);
			$remotePrimary = is_string($remote['primaryCategory'] ?? null) ? strtolower(trim($remote['primaryCategory'])) : '';
			$remoteSecondary = is_array($remote['secondaryCategories'] ?? null) ? array_values($remote['secondaryCategories']) : [];

			if ($canInstall && '' !== $remotePrimary && isset($installedByPrimary[$remotePrimary]) && $installedByPrimary[$remotePrimary]['slug'] !== $slug) {
				$owner = $installedByPrimary[$remotePrimary];
				$canInstall = false;
				$blockReason = sprintf(
					'Primary category "%s" is already claimed by installed plugin "%s" (%s).',
					$remotePrimary,
					$owner['name'],
					$owner['slug'],
				);
			}

			$bySlug[$slug] = [
				'slug' => $slug,
				'name' => (string) $remote['name'],
				'description' => (string) $remote['description'],
				'kind' => (string) $remote['kind'],
				'category' => (string) $remote['category'],
				'primaryCategory' => $remotePrimary,
				'secondaryCategories' => $remoteSecondary,
				'tags' => is_array($remote['tags']) ? $remote['tags'] : [],
				'latestVersion' => (string) $remote['latestVersion'],
				'installedVersion' => null,
				'updateAvailable' => false,
				'installed' => false,
				'builtIn' => false,
				'active' => false,
				'activeSites' => [],
				'edition' => (string) $remote['edition'],
				'source' => (string) $remote['source'],
				'state' => $state->value,
				'authors' => is_array($remote['authors']) ? $remote['authors'] : [],
				'license' => (string) $remote['license'],
				'iconUrl' => $remote['iconUrl'] ?? null,
				'screenshots' => is_array($remote['screenshots']) ? $remote['screenshots'] : [],
				'signedBy' => $remote['signedBy'] ?? null,
				'verifiedSignature' => (bool) ($remote['verifiedSignature'] ?? false),
				'iikitiVersion' => (string) ($remote['iikitiVersion'] ?? ''),
				'scope' => (string) ($remote['scope'] ?? PluginManifest::SCOPE_SITE),
				'activationMode' => (string) ($remote['activationMode'] ?? PluginManifest::ACTIVATION_OPT_IN),
				'canInstall' => $canInstall,
				'blockReason' => $blockReason,
				'privacy' => [],
				'permissions' => [],
				'outboundChannels' => [],
				'auditActions' => [],
			];
		}

		foreach ($installed as $slug => $entry) {
			$manifest = $entry['manifest'];
			$installInfo = $entry['installInfo'];
			$builtIn = true === ($entry['builtIn'] ?? false);
			$activeSites = $activeByPlugin[$slug] ?? [];
			$isAppScoped = in_array($manifest->scope, [PluginManifest::SCOPE_APPLICATION, PluginManifest::SCOPE_BOTH], true);
			$active = [] !== $activeSites ||
				PluginManifest::ACTIVATION_REQUIRED === $manifest->activationMode ||
				($isAppScoped && [] !== $this->pluginManager->getActiveApplications($slug));

			if (isset($bySlug[$slug])) {
				$remoteLatest = $bySlug[$slug]['latestVersion'];
				$updateAvailable = !$builtIn && '' !== $remoteLatest && version_compare($remoteLatest, $manifest->version, '>');
				$bySlug[$slug]['installed'] = true;
				$bySlug[$slug]['installedVersion'] = $manifest->version;
				$bySlug[$slug]['updateAvailable'] = $updateAvailable;
				$bySlug[$slug]['builtIn'] = $builtIn;
				$bySlug[$slug]['active'] = $active;
				$bySlug[$slug]['activeSites'] = $activeSites;
				$bySlug[$slug]['privacy'] = $manifest->privacy;
				$bySlug[$slug]['permissions'] = $manifest->permissions;
				$bySlug[$slug]['outboundChannels'] = $manifest->outboundChannels;
				$bySlug[$slug]['auditActions'] = $manifest->auditActions;
				$remotePrimary = $bySlug[$slug]['primaryCategory'];
				if (!$updateAvailable || '' === $remotePrimary) {
					$bySlug[$slug]['category'] = $manifest->getTopLevelCategory();
					$bySlug[$slug]['primaryCategory'] = $manifest->primaryCategory;
					$bySlug[$slug]['secondaryCategories'] = $manifest->secondaryCategories;
					if (!$builtIn) {
						$localState = null !== $installInfo ? $installInfo->state : PluginState::PendingReview;
						[$recomputedCanInstall, $recomputedBlockReason] = $this->evaluateInstallability($localState, false);
						$bySlug[$slug]['canInstall'] = $recomputedCanInstall;
						$bySlug[$slug]['blockReason'] = $recomputedBlockReason;
					}
				} elseif (isset($installedByPrimary[$remotePrimary]) && $installedByPrimary[$remotePrimary]['slug'] !== $slug) {
					$owner = $installedByPrimary[$remotePrimary];
					$bySlug[$slug]['canInstall'] = false;
					$bySlug[$slug]['blockReason'] = sprintf(
						'Primary category "%s" is already claimed by installed plugin "%s" (%s).',
						$remotePrimary,
						$owner['name'],
						$owner['slug'],
					);
				}
				if ($builtIn) {
					$bySlug[$slug]['canInstall'] = false;
					$bySlug[$slug]['blockReason'] = null;
				}
				continue;
			}

			$state = null !== $installInfo ? $installInfo->state : ($builtIn ? PluginState::Published : PluginState::PendingReview);
			[$canInstall, $blockReason] = $this->evaluateInstallability($state, $builtIn);

			$bySlug[$slug] = [
				'slug' => $manifest->slug,
				'name' => $manifest->name,
				'description' => $manifest->description,
				'kind' => $manifest->kind,
				'category' => $manifest->getTopLevelCategory(),
				'primaryCategory' => $manifest->primaryCategory,
				'secondaryCategories' => $manifest->secondaryCategories,
				'tags' => $manifest->tags,
				'latestVersion' => $manifest->version,
				'installedVersion' => $manifest->version,
				'updateAvailable' => false,
				'installed' => true,
				'builtIn' => $builtIn,
				'active' => $active,
				'activeSites' => $activeSites,
				'edition' => $manifest->edition,
				'source' => $installInfo?->source->value ?? ($builtIn ? 'built_in' : 'manual'),
				'state' => $state->value,
				'authors' => $manifest->authors,
				'license' => $manifest->license,
				'iconUrl' => null,
				'screenshots' => [],
				'signedBy' => $installInfo?->signedBy,
				'verifiedSignature' => $builtIn || (null !== $installInfo?->signature && '' !== $installInfo->signature),
				'iikitiVersion' => $manifest->iikitiVersion,
				'scope' => $manifest->scope,
				'activationMode' => $manifest->activationMode,
				'canInstall' => $canInstall,
				'blockReason' => $blockReason,
				'privacy' => $manifest->privacy,
				'permissions' => $manifest->permissions,
				'outboundChannels' => $manifest->outboundChannels,
				'auditActions' => $manifest->auditActions,
			];
		}

		return array_values($bySlug);
	}

	/**
	 * @return array{0: bool, 1: ?string}
	 */
	private function evaluateInstallability(PluginState $state, bool $builtIn): array
	{
		if ($builtIn) {
			return [false, null];
		}

		try {
			$this->validator->enforceState($state, $this->allowNonApproved, $this->environment);

			return [true, null];
		} catch (PluginStateException $exception) {
			return [false, $exception->getMessage()];
		}
	}

	/**
	 * @param list<array<string, mixed>> $items
	 * @param list<string>               $remoteCategories
	 *
	 * @return list<string>
	 */
	private function collectCategories(array $items, array $remoteCategories): array
	{
		$categories = $remoteCategories;
		foreach ($items as $item) {
			if (is_string($item['category'] ?? null) && '' !== $item['category']) {
				$categories[] = $item['category'];
			}
		}
		$unique = array_values(array_unique($categories));
		sort($unique);

		return $unique;
	}
}
