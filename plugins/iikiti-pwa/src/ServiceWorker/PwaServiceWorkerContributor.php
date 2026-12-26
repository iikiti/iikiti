<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\ServiceWorker;

use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\ServiceWorker\ServiceWorkerFragment;
use iikiti\CMS\ServiceWorker\ServiceWorkerScriptContributorInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Pwa\Cache\CachingPresetCatalog;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use iikiti\Extension\Pwa\Settings\PwaSettingsValidator;
use Symfony\Contracts\Service\ResetInterface;

final class PwaServiceWorkerContributor implements ServiceWorkerScriptContributorInterface, ResetInterface
{
	/** @var array<int, array<string, mixed>> */
	private array $memoizedValues = [];

	private ?string $memoizedRuntimeJs = null;

	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
		private readonly SettingsManager $settingsManager,
		private readonly ConsentGateInterface $consentGate,
		private readonly ?string $runtimeBundlePath = null,
		private readonly ?ObjectRepository $objectRepository = null,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->memoizedValues = [];
		$this->memoizedRuntimeJs = null;
	}

	#[\Override]
	public function getKey(): string
	{
		return PwaSettingsSchemaProvider::PLUGIN_SLUG;
	}

	#[\Override]
	public function getPriority(): int
	{
		return 50;
	}

	#[\Override]
	public function supports(Site $site): bool
	{
		$siteId = $site->getId();
		if (null === $siteId) {
			return false;
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return false;
		}
		if (!$this->activationChecker->isActiveForSite(PwaSettingsSchemaProvider::PLUGIN_SLUG, $site)) {
			return false;
		}

		$values = $this->readValues((int) $siteId);
		if (false === ($values['enabled'] ?? false) || false === ($values['offlineEnabled'] ?? false)) {
			return false;
		}

		$preset = (string) ($values['preset'] ?? CachingPresetCatalog::PRESET_STATIC_SITE);

		return CachingPresetCatalog::PRESET_OFF !== $preset;
	}

	#[\Override]
	public function contribute(Site $site): ServiceWorkerFragment
	{
		$siteId = (int) $site->getId();
		$values = $this->readValues($siteId);
		$cacheVersion = max(1, (int) ($values['cacheVersion'] ?? 1));
		$preset = (string) ($values['preset'] ?? CachingPresetCatalog::PRESET_STATIC_SITE);
		$customRules = is_array($values['routeRules'] ?? null) ? array_values($values['routeRules']) : [];
		$rules = CachingPresetCatalog::resolveRules($preset, $customRules);
		$precacheUrls = is_array($values['precacheUrls'] ?? null) ? array_values($values['precacheUrls']) : [];
		$requireConsent = (bool) ($values['requireFunctionalConsent'] ?? true);
		$consentEnforced = $this->consentGate->isEnforcedForSite($siteId);
		$timeoutMs = max(1000, min(10_000, (int) ($values['navigationTimeoutMs'] ?? 4000)));
		$offlineUrl = $this->resolveOfflineUrl($site, $values);

		$config = [
			'siteId' => $siteId,
			'cacheVersion' => $cacheVersion,
			'offlineUrl' => $offlineUrl,
			'precacheUrls' => $precacheUrls,
			'rules' => $rules,
			'navigationTimeoutMs' => $timeoutMs,
			'requireFunctionalConsent' => $requireConsent,
			'consentEnforced' => $consentEnforced,
			'reservedPrefixes' => PwaSettingsValidator::RESERVED_PREFIXES,
			'hashedBuildRegex' => CachingPresetCatalog::HASHED_BUILD_ASSET_REGEX,
		];

		$configHash = substr(hash('sha256', json_encode($config, JSON_THROW_ON_ERROR)), 0, 12);
		$cachePrefix = sprintf('iikiti-pwa-%d-v%d-%s', $siteId, $cacheVersion, $configHash);
		$config['cachePrefix'] = $cachePrefix;
		$config['precacheCacheName'] = $cachePrefix.'-precache';
		$config['runtimeCacheName'] = $cachePrefix.'-runtime';
		$config['metaCacheName'] = sprintf('iikiti-pwa-%d-meta', $siteId);

		$runtimeJs = $this->loadRuntimeBundle();
		$configJson = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

		return new ServiceWorkerFragment(
			script: 'self.__IIKITI_PWA__ = '.$configJson.";\n".$runtimeJs,
			versionInputs: [
				'siteId' => $siteId,
				'cacheVersion' => $cacheVersion,
				'configHash' => $configHash,
			],
			needsFetchHandler: true,
			activeCachePrefixes: [$cachePrefix, sprintf('iikiti-pwa-%d-meta', $siteId)],
		);
	}

	/** @param array<string, mixed> $values */
	private function resolveOfflineUrl(Site $site, array $values): string
	{
		if ('page' !== ($values['fallbackMode'] ?? 'builtin')) {
			return '/_pwa/offline';
		}

		$pageId = trim((string) ($values['fallbackPageId'] ?? ''));
		if ('' === $pageId || !ctype_digit($pageId) || null === $this->objectRepository) {
			return '/_pwa/offline';
		}

		$page = $this->objectRepository->find((int) $pageId);
		if (!$page instanceof DbObject || (int) $page->getSiteId() !== (int) $site->getId() || !$page->isPublished()) {
			return '/_pwa/offline';
		}
		if (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($page, $site)) {
			return '/_pwa/offline';
		}

		$path = $page->getProperties()->get('path')?->getValue();
		if (!is_string($path) || '' === trim($path)) {
			$slug = $page->getProperties()->get('slug')?->getValue();
			$path = is_string($slug) && '' !== trim($slug) ? '/'.ltrim(trim($slug), '/') : '';
		}
		if ('' === $path) {
			return '/_pwa/offline';
		}
		$normalized = '/'.ltrim(trim($path), '/');
		if (str_starts_with($normalized, '//') || str_contains($normalized, '..')) {
			return '/_pwa/offline';
		}

		return $normalized;
	}

	private function loadRuntimeBundle(): string
	{
		if (null !== $this->memoizedRuntimeJs) {
			return $this->memoizedRuntimeJs;
		}
		$bundlePath = $this->runtimeBundlePath ?? dirname(__DIR__, 2).'/public/dist/sw-pwa.js';
		$this->memoizedRuntimeJs = is_file($bundlePath) ? (string) file_get_contents($bundlePath) : '';

		return $this->memoizedRuntimeJs;
	}

	/** @return array<string, mixed> */
	private function readValues(int $siteId): array
	{
		if (array_key_exists($siteId, $this->memoizedValues)) {
			return $this->memoizedValues[$siteId];
		}
		$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		$this->memoizedValues[$siteId] = $values;

		return $values;
	}
}
