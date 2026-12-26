<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Settings;

use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsValidatorInterface;
use iikiti\Extension\Pwa\Cache\CachingPresetCatalog;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class PwaSettingsValidator implements SettingsValidatorInterface
{
	public const int MAX_PRECACHE_URLS = 50;
	public const int MAX_ROUTE_RULES = 20;
	public const int MAX_RULE_ENTRIES = 200;
	public const int MAX_RULE_AGE_SECONDS = 31_536_000;

	/** @var list<string> */
	public const array RESERVED_PREFIXES = [
		'/admin',
		'/api',
		'/_preview',
		'/_push',
		'/_pwa',
		'/_editor',
		'/_privacy',
		'/_iikiti',
		'/_profiler',
		'/_wdt',
		'/login',
		'/logout',
		'/sw.js',
		'/manifest.webmanifest',
	];

	/** @var list<string> */
	private const array ALLOWED_RULE_KEYS = [
		'pathPrefix',
		'strategy',
		'maxEntries',
		'maxAgeSeconds',
	];

	/**
	 * @param iterable<DigitalAssetDeliveryGuardInterface> $deliveryGuards
	 */
	public function __construct(
		private ?ObjectRepository $objectRepository = null,
		private ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		#[AutowireIterator('iikiti.digital_asset_delivery_guard')]
		private iterable $deliveryGuards = [],
	) {
	}

	#[\Override]
	public function supports(string $namespace): bool
	{
		return PwaSettingsSchemaProvider::NAMESPACE === $namespace;
	}

	#[\Override]
	public function validate(SettingsSchema $schema, SettingsScope $scope, int $targetId, array $values, array $current): array
	{
		$errors = [];

		$this->validateTextLength($values, 'name', 120, $errors);
		$this->validateTextLength($values, 'shortName', 40, $errors);
		$this->validateTextLength($values, 'description', 300, $errors);
		$this->validateTextLength($values, 'promptTitle', 80, $errors);
		$this->validateTextLength($values, 'promptMessage', 240, $errors);
		$this->validateTextLength($values, 'offlineHeading', 120, $errors);
		$this->validateTextLength($values, 'offlineMessage', 400, $errors);

		foreach (['themeColor', 'backgroundColor'] as $colorKey) {
			$color = (string) ($values[$colorKey] ?? '');
			if ('' !== $color && 1 !== preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
				$errors[] = sprintf('%s must be a 6-digit hex color (e.g. #1e293b).', $colorKey);
			}
		}

		$startUrl = (string) ($values['startUrl'] ?? '/');
		if (!$this->isSafeRootRelativePath($startUrl, allowReserved: false)) {
			$errors[] = 'startUrl must be a safe same-origin root-relative path outside reserved prefixes.';
		}

		$precacheUrls = $values['precacheUrls'] ?? [];
		if (is_array($precacheUrls)) {
			if (count($precacheUrls) > self::MAX_PRECACHE_URLS) {
				$errors[] = sprintf('precacheUrls cannot exceed %d entries.', self::MAX_PRECACHE_URLS);
			}
			foreach ($precacheUrls as $idx => $url) {
				if (!is_string($url) || !$this->isSafeRootRelativePath($url, allowReserved: false)) {
					$errors[] = sprintf('precacheUrls[%d] must be a safe same-origin root-relative path outside reserved prefixes.', (int) $idx);
				}
			}
		}

		$routeRules = $values['routeRules'] ?? [];
		if (!is_array($routeRules)) {
			$errors[] = 'routeRules must be a JSON array.';
		} else {
			if (count($routeRules) > self::MAX_ROUTE_RULES) {
				$errors[] = sprintf('routeRules cannot exceed %d rules.', self::MAX_ROUTE_RULES);
			}
			foreach ($routeRules as $idx => $rule) {
				$this->validateRouteRule((int) $idx, $rule, $errors);
			}
		}

		$site = null;
		if ($targetId > 0 && null !== $this->objectRepository) {
			$foundSite = $this->objectRepository->find($targetId);
			$site = $foundSite instanceof Site ? $foundSite : null;
		}

		foreach ([
			'icon192AssetId' => 192,
			'icon512AssetId' => 512,
			'iconMaskableAssetId' => 512,
			'offlineLogoAssetId' => 0,
		] as $assetKey => $minDimension) {
			$assetId = trim((string) ($values[$assetKey] ?? ''));
			if ('' === $assetId) {
				continue;
			}
			$this->validateDamAsset($assetKey, $assetId, $targetId, $site, $minDimension, $errors);
		}

		$fallbackMode = (string) ($values['fallbackMode'] ?? 'builtin');
		$fallbackPageId = trim((string) ($values['fallbackPageId'] ?? ''));
		if ('page' === $fallbackMode) {
			if ('' === $fallbackPageId || !ctype_digit($fallbackPageId)) {
				$errors[] = 'fallbackPageId must be a valid published page ID when fallbackMode is "page".';
			} elseif (null !== $this->objectRepository) {
				$page = $this->objectRepository->find((int) $fallbackPageId);
				if (!$page instanceof DbObject || ($targetId > 0 && (int) $page->getSiteId() !== $targetId) || !$page->isPublished()) {
					$errors[] = 'fallbackPageId must reference a published page on the same site.';
				} elseif (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($page, $site)) {
					$errors[] = 'fallbackPageId must reference a publicly accessible page.';
				}
			}
		}

		return $errors;
	}

	public function isSafeRootRelativePath(string $path, bool $allowReserved = false): bool
	{
		if ('' === $path || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
			return false;
		}
		if (1 === preg_match('/[\x00-\x1f\x7f\\\\]/', $path)) {
			return false;
		}
		if (str_contains($path, '://') || str_contains($path, '?') || str_contains($path, '#')) {
			return false;
		}

		$decoded = rawurldecode($path);
		if (str_contains($decoded, '\\') || str_contains($decoded, '..') || str_starts_with($decoded, '//')) {
			return false;
		}

		if (!$allowReserved) {
			$lower = strtolower($decoded);
			foreach (self::RESERVED_PREFIXES as $prefix) {
				if ($lower === $prefix || str_starts_with($lower, $prefix.'/')) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param list<string> $errors
	 */
	private function validateRouteRule(int $idx, mixed $rule, array &$errors): void
	{
		if (!is_array($rule)) {
			$errors[] = sprintf('routeRules[%d] must be an object.', $idx);

			return;
		}

		foreach (array_keys($rule) as $ruleKey) {
			if (!in_array((string) $ruleKey, self::ALLOWED_RULE_KEYS, true)) {
				$errors[] = sprintf('routeRules[%d] contains unsupported key "%s".', $idx, (string) $ruleKey);
			}
		}

		$pathPrefix = $rule['pathPrefix'] ?? null;
		if (!is_string($pathPrefix) || !$this->isSafeRootRelativePath($pathPrefix, allowReserved: false)) {
			$errors[] = sprintf('routeRules[%d].pathPrefix must be a safe root-relative path outside reserved prefixes.', $idx);

			return;
		}

		$strategy = $rule['strategy'] ?? null;
		if (!is_string($strategy) || !in_array($strategy, CachingPresetCatalog::VALID_STRATEGIES, true)) {
			$errors[] = sprintf('routeRules[%d].strategy must be one of: %s.', $idx, implode(', ', CachingPresetCatalog::VALID_STRATEGIES));
		}

		if (CachingPresetCatalog::STRATEGY_CACHE_FIRST === $strategy && CachingPresetCatalog::isUnHashedBuildPath($pathPrefix)) {
			$errors[] = sprintf('routeRules[%d] cannot use cache_first on un-hashed /build/ paths.', $idx);
		}

		$maxEntries = $rule['maxEntries'] ?? 50;
		if (!is_int($maxEntries) || $maxEntries < 1 || $maxEntries > self::MAX_RULE_ENTRIES) {
			$errors[] = sprintf('routeRules[%d].maxEntries must be an integer between 1 and %d.', $idx, self::MAX_RULE_ENTRIES);
		}

		$maxAgeSeconds = $rule['maxAgeSeconds'] ?? 86_400;
		if (!is_int($maxAgeSeconds) || $maxAgeSeconds < 60 || $maxAgeSeconds > self::MAX_RULE_AGE_SECONDS) {
			$errors[] = sprintf('routeRules[%d].maxAgeSeconds must be an integer between 60 and %d.', $idx, self::MAX_RULE_AGE_SECONDS);
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<string>         $errors
	 */
	private function validateTextLength(array $values, string $key, int $maxLength, array &$errors): void
	{
		$value = (string) ($values[$key] ?? '');
		if (mb_strlen($value) > $maxLength) {
			$errors[] = sprintf('%s cannot exceed %d characters.', $key, $maxLength);
		}
	}

	/**
	 * @param list<string> $errors
	 */
	private function validateDamAsset(
		string $key,
		string $assetId,
		int $siteId,
		?Site $site,
		int $minDimension,
		array &$errors,
	): void {
		if (!ctype_digit($assetId)) {
			$errors[] = sprintf('%s must be a valid DAM asset ID.', $key);

			return;
		}
		if (null === $this->objectRepository) {
			return;
		}

		$asset = $this->objectRepository->find((int) $assetId);
		if (!$asset instanceof AbstractDigitalAsset) {
			$errors[] = sprintf('%s does not reference a digital asset.', $key);

			return;
		}

		if ($siteId > 0 && (int) $asset->getSiteId() !== $siteId) {
			$errors[] = sprintf('%s must belong to the same site.', $key);

			return;
		}

		if ($asset->isEffectivelyPrivate()) {
			$errors[] = sprintf('%s must reference a public, non-expired asset.', $key);

			return;
		}

		if (null !== $this->sectionAccessEvaluator && !$this->sectionAccessEvaluator->isPubliclyAccessible($asset, $site)) {
			$errors[] = sprintf('%s must not reside in a restricted folder.', $key);

			return;
		}

		$mimeType = strtolower($asset->getMimeType());
		if (!in_array($mimeType, ['image/png', 'image/webp'], true)) {
			$errors[] = sprintf('%s must be image/png or image/webp.', $key);

			return;
		}

		if ($minDimension > 0) {
			$width = $asset->getWidth();
			$height = $asset->getHeight();
			if (null === $width || null === $height || $width < $minDimension || $height < $minDimension) {
				$errors[] = sprintf('%s must be at least %dx%d pixels.', $key, $minDimension, $minDimension);

				return;
			}
			if ($width !== $height) {
				$errors[] = sprintf('%s must be a square image (%dx%d).', $key, $width, $height);

				return;
			}
		}

		foreach ($this->deliveryGuards as $guard) {
			try {
				$guard->assertCanDeliver($asset, $asset->getChecksum());
			} catch (AccessDeniedHttpException) {
				$errors[] = sprintf('%s cannot be delivered (blocked by security guard).', $key);

				return;
			}
		}
	}
}
