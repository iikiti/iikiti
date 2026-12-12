<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\LogicalObjectTypeInterface;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Service\DigitalAssetSerializer;
use iikiti\CMS\Service\LocalizedPropertyResolver;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentOptimization\StructuredData\KnowledgeGraphBuilder;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataProviderRegistry;

final class SeoMetadataResolver
{
	/** Social crawlers reliably support JPEG, PNG, and GIF (preferring JPEG/PNG over AVIF). */
	private const PREFERRED_SOCIAL_MIMES = ['image/jpeg', 'image/png', 'image/gif'];

	public function __construct(
		private readonly ContentOptimizationSettings $settings,
		private readonly PageSeoSettingsNormalizer $pageSettingsNormalizer,
		private readonly ?DigitalAssetRepository $digitalAssets = null,
		private readonly ?DigitalAssetVariantRepository $digitalAssetVariants = null,
		private readonly ?LocalizedPropertyResolver $localizedProperties = null,
		private readonly ?StructuredDataProviderRegistry $structuredDataProviders = null,
		private readonly ?KnowledgeGraphBuilder $knowledgeGraph = null,
		private readonly ?BreadcrumbTrailResolver $breadcrumbs = null,
	) {
	}

	/**
	 * Resolve display-ready SEO values without producing markup or encoding.
	 *
	 * Stable output fields are title, description, canonicalUrl, robots.index,
	 * robots.follow, openGraph.title/description/siteName/type/image/imageWidth/
	 * imageHeight/imageAlt/url, twitter.card/title/description/image/imageWidth/
	 * imageHeight/imageAlt, and structuredData. Callers must escape values for
	 * their output context (including Twig escaping or JSON_HEX flags for JSON).
	 *
	 * @param array<string, mixed> $applicationDefaults Validated application settings
	 * @param array<string, mixed> $siteOverrides       Validated partial site overrides
	 * @param array<string, mixed> $pageSettings        Validated page SEO settings
	 * @param list<int>            $objectTermIds       Taxonomy term IDs attached to the object
	 *
	 * @return array{
	 *     title: string,
	 *     description: string,
	 *     canonicalUrl: string,
	 *     robots: array{index: string, follow: string, noarchive?: bool, noimageindex?: bool, nosnippet?: bool, content?: string},
	 *     openGraph: array{
	 *         title: string,
	 *         description: string,
	 *         siteName: string,
	 *         type: string,
	 *         image: string,
	 *         imageWidth: ?int,
	 *         imageHeight: ?int,
	 *         imageAlt: string,
	 *         url: string
	 *     },
	 *     twitter: array{
	 *         card: string,
	 *         title: string,
	 *         description: string,
	 *         image: string,
	 *         imageWidth: ?int,
	 *         imageHeight: ?int,
	 *         imageAlt: string,
	 *         site?: string,
	 *         creator?: string
	 *     },
	 *     structuredData: list<array<string,mixed>>
	 * }
	 */
	public function resolve(
		array $applicationDefaults,
		array $siteOverrides,
		array $pageSettings,
		string $pageTitle,
		string $pageUrl,
		string $siteName,
		?Site $site = null,
		?DbObject $object = null,
		?Template $template = null,
		?string $locale = null,
		string $routeKind = 'page',
		array $objectTermIds = [],
	): array {
		$effective = $this->settings->resolve($applicationDefaults, $siteOverrides)['effective'];
		$seoDefaults = is_array($effective['seo'] ?? null) ? $effective['seo'] : [];
		$structuredDataSettings = is_array($effective['structuredData'] ?? null) ? $effective['structuredData'] : [];
		$resolvedSite = $site ?? $this->currentSite();
		$schemaCatalog = null !== $resolvedSite && null !== $this->structuredDataProviders ?
			$this->structuredDataProviders->catalogForSite($resolvedSite, $structuredDataSettings) :
			null;
		try {
			$page = $this->pageSettingsNormalizer->normalize($pageSettings, $schemaCatalog, strictCatalog: false);
		} catch (\InvalidArgumentException) {
			// Invalid legacy SEO values must not turn a public route into a 500 or index unsafe content.
			$page = [
				'iikiti_content_optimization_robots_index' => 'noindex',
				'iikiti_content_optimization_robots_follow' => 'nofollow',
			];
		}

		$seoTitle = $this->pageValue($page, 'iikiti_content_optimization_title');
		$title = '' !== $seoTitle ?
			$seoTitle :
			$this->resolveTitleTemplate($this->stringValue($seoDefaults['titleTemplate'] ?? ''), $pageTitle, $siteName);
		$description = $this->inherit(
			$this->pageValue($page, 'iikiti_content_optimization_description'),
			$this->stringValue($seoDefaults['defaultDescription'] ?? ''),
		);

		$canonicalUrl = $this->pageValue($page, 'iikiti_content_optimization_canonical_url');
		if ('' === $canonicalUrl) {
			$canonicalUrl = $pageUrl;
		} else {
			$canonicalUrl = $this->resolveUrl($canonicalUrl, $pageUrl);
		}

		$defaultRobots = is_array($seoDefaults['defaultRobots'] ?? null) ? $seoDefaults['defaultRobots'] : [];
		$templateRobots = is_array($seoDefaults['templateTypeDefaults'][$routeKind]['robots'] ?? null) ?
			$seoDefaults['templateTypeDefaults'][$routeKind]['robots'] :
			[];
		$logicalType = $object instanceof LogicalObjectTypeInterface ?
			$object->getLogicalObjectType() :
			($object instanceof Page ? 'page' : null);
		$objectTypeRobots = null !== $logicalType && is_array($seoDefaults['objectTypeDefaults'][$logicalType]['robots'] ?? null) ?
			$seoDefaults['objectTypeDefaults'][$logicalType]['robots'] :
			[];

		$effectiveRobotsBase = array_replace($defaultRobots, $templateRobots, $objectTypeRobots);
		$robotsIndex = $this->inherit(
			$this->pageValue($page, 'iikiti_content_optimization_robots_index'),
			$this->stringValue($effectiveRobotsBase['index'] ?? 'index'),
		);
		$robotsFollow = $this->inherit(
			$this->pageValue($page, 'iikiti_content_optimization_robots_follow'),
			$this->stringValue($effectiveRobotsBase['follow'] ?? 'follow'),
		);
		$noarchivePage = $this->pageValue($page, 'iikiti_content_optimization_robots_noarchive');
		$noarchive = 'noarchive' === $noarchivePage || ('archive' !== $noarchivePage && true === ($effectiveRobotsBase['noarchive'] ?? false));
		$noimageindexPage = $this->pageValue($page, 'iikiti_content_optimization_robots_noimageindex');
		$noimageindex = 'noimageindex' === $noimageindexPage || ('imageindex' !== $noimageindexPage && true === ($effectiveRobotsBase['noimageindex'] ?? false));
		$nosnippetPage = $this->pageValue($page, 'iikiti_content_optimization_robots_nosnippet');
		$nosnippet = 'nosnippet' === $nosnippetPage || ('snippet' !== $nosnippetPage && true === ($effectiveRobotsBase['nosnippet'] ?? false));

		$directives = [$robotsIndex, $robotsFollow];
		if ($noarchive) {
			$directives[] = 'noarchive';
		}
		if ($noimageindex) {
			$directives[] = 'noimageindex';
		}
		if ($nosnippet) {
			$directives[] = 'nosnippet';
		}
		$robots = [
			'index' => $robotsIndex,
			'follow' => $robotsFollow,
		];
		if ($noarchive || $noimageindex || $nosnippet) {
			$robots['noarchive'] = $noarchive;
			$robots['noimageindex'] = $noimageindex;
			$robots['nosnippet'] = $nosnippet;
			$robots['content'] = implode(',', $directives);
		}

		$openGraphTitle = $this->inherit($this->pageValue($page, 'iikiti_content_optimization_og_title'), $title);
		$openGraphDescription = $this->inherit($this->pageValue($page, 'iikiti_content_optimization_og_description'), $description);

		$openGraphMedia = $this->resolveSocialImage($page['iikiti_content_optimization_og_image'] ?? '', $pageUrl, $resolvedSite);
		if ('' === $openGraphMedia['image']) {
			$openGraphMedia = $this->resolveSocialImage($seoDefaults['defaultSocialImage'] ?? '', $pageUrl, $resolvedSite);
		}

		$twitterMedia = $this->resolveSocialImage($page['iikiti_content_optimization_twitter_image'] ?? '', $pageUrl, $resolvedSite);
		if ('' === $twitterMedia['image']) {
			$twitterMedia = $openGraphMedia;
		}

		$openGraph = [
			'title' => $openGraphTitle,
			'description' => $openGraphDescription,
			'siteName' => $siteName,
			'type' => $this->inherit($this->pageValue($page, 'iikiti_content_optimization_og_type'), 'website'),
			'image' => $openGraphMedia['image'],
			'imageWidth' => $openGraphMedia['imageWidth'],
			'imageHeight' => $openGraphMedia['imageHeight'],
			'imageAlt' => $openGraphMedia['imageAlt'],
			'url' => $canonicalUrl,
		];

		$kgSettings = is_array($effective['knowledgeGraph'] ?? null) ? $effective['knowledgeGraph'] : [];
		$breadcrumbSettings = is_array($effective['breadcrumbs'] ?? null) ? $effective['breadcrumbs'] : [];
		$socialDefaults = is_array($seoDefaults['social'] ?? null) ? $seoDefaults['social'] : [];

		$structuredData = $this->buildStructuredData(
			$pageTitle,
			$description,
			$siteName,
			$pageUrl,
			$canonicalUrl,
			$resolvedSite,
			$object,
			$template,
			$page,
			$openGraph,
			$locale,
			$structuredDataSettings,
			$kgSettings,
			$breadcrumbSettings,
			$objectTermIds,
		);

		return [
			'title' => $title,
			'description' => $description,
			'canonicalUrl' => $canonicalUrl,
			'robots' => $robots,
			'openGraph' => $openGraph,
			'twitter' => [
				'card' => $this->inherit($this->pageValue($page, 'iikiti_content_optimization_twitter_card'), 'summary_large_image'),
				'title' => $this->inherit(
					$this->pageValue($page, 'iikiti_content_optimization_twitter_title'),
					$this->inherit($openGraphTitle, $title),
				),
				'description' => $this->inherit(
					$this->pageValue($page, 'iikiti_content_optimization_twitter_description'),
					$this->inherit($openGraphDescription, $description),
				),
				'image' => $twitterMedia['image'],
				'imageWidth' => $twitterMedia['imageWidth'],
				'imageHeight' => $twitterMedia['imageHeight'],
				'imageAlt' => $twitterMedia['imageAlt'],
				'site' => $this->stringValue($socialDefaults['twitterSite'] ?? ''),
				'creator' => $this->inherit(
					$this->pageValue($page, 'iikiti_content_optimization_twitter_creator'),
					$this->stringValue($socialDefaults['defaultTwitterCreator'] ?? ''),
				),
			],
			'structuredData' => $structuredData,
		];
	}

	/**
	 * @return array{image: string, imageWidth: ?int, imageHeight: ?int, imageAlt: string}
	 */
	private function resolveSocialImage(mixed $source, string $pageUrl, ?Site $site): array
	{
		$empty = ['image' => '', 'imageWidth' => null, 'imageHeight' => null, 'imageAlt' => ''];
		if (is_string($source)) {
			$trimmed = trim($source);
			if ('' === $trimmed) {
				return $empty;
			}

			return [
				'image' => $this->resolveUrl($trimmed, $pageUrl),
				'imageWidth' => null,
				'imageHeight' => null,
				'imageAlt' => '',
			];
		}

		if (!is_array($source)) {
			return $empty;
		}

		$kind = is_string($source['source'] ?? null) ? strtolower(trim($source['source'])) : '';
		if ('url' === $kind) {
			$url = is_string($source['url'] ?? null) ? trim($source['url']) : '';
			if ('' === $url) {
				return $empty;
			}

			return [
				'image' => $this->resolveUrl($url, $pageUrl),
				'imageWidth' => null,
				'imageHeight' => null,
				'imageAlt' => '',
			];
		}

		if ('asset' !== $kind || null === $this->digitalAssets) {
			return $empty;
		}

		$assetId = $source['assetId'] ?? null;
		if (!is_int($assetId) || $assetId < 1) {
			return $empty;
		}

		if (null === $site) {
			return $empty;
		}

		$asset = $this->digitalAssets->findAccessibleToSite($assetId, $site);

		// Never expose private, expired-private, or ungranted assets to unauthenticated social crawlers.
		if (!$asset instanceof AbstractDigitalAsset || $asset->isEffectivelyPrivate()) {
			return $empty;
		}

		$variants = null !== $this->digitalAssetVariants ?
			$this->digitalAssetVariants->findByAsset($asset) :
			[];

		$selected = $this->selectSocialVariant($asset, $variants);
		$relativeUrl = DigitalAssetSerializer::buildAssetUrl($asset->getPublicToken(), $selected['key'], $selected['checksum']);

		return [
			'image' => $this->resolveUrl($relativeUrl, $pageUrl),
			'imageWidth' => $selected['width'] ?? $asset->getWidth(),
			'imageHeight' => $selected['height'] ?? $asset->getHeight(),
			'imageAlt' => $this->resolveAssetDefaultAlt($asset),
		];
	}

	/**
	 * Picks the best social-crawler-safe image variant, preferring JPEG/PNG/GIF
	 * (`preview`, then `w1280_jpg`/`w1280_png` or closest responsive variant, then
	 * `original`) over WebP/AVIF for maximum compatibility with Open Graph and
	 * Twitter Card scrapers.
	 *
	 * @param list<DigitalAssetVariant> $variants
	 *
	 * @return array{key: string, width: ?int, height: ?int, checksum: ?string}
	 */
	private function selectSocialVariant(AbstractDigitalAsset $asset, array $variants): array
	{
		$previewPreferred = null;
		$previewWebp = null;
		/** @var list<DigitalAssetVariant> $preferredResponsive */
		$preferredResponsive = [];
		/** @var list<DigitalAssetVariant> $webpResponsive */
		$webpResponsive = [];

		foreach ($variants as $variant) {
			if ($variant->isFocalCrop()) {
				continue;
			}
			$key = $variant->getKey();
			$mime = strtolower(trim($variant->getMimeType()));
			if ('preview' === $key) {
				if (in_array($mime, self::PREFERRED_SOCIAL_MIMES, true)) {
					$previewPreferred = $variant;
				} elseif ('image/webp' === $mime) {
					$previewWebp = $variant;
				}
				continue;
			}

			if (1 === preg_match('/^w\d+_[a-z0-9]+$/i', $key) && null !== $variant->getWidth()) {
				if (in_array($mime, self::PREFERRED_SOCIAL_MIMES, true)) {
					$preferredResponsive[] = $variant;
				} elseif ('image/webp' === $mime) {
					$webpResponsive[] = $variant;
				}
			}
		}

		if (null !== $previewPreferred) {
			return $this->variantDescriptor($previewPreferred);
		}

		$bestPreferred = $this->pickClosestToTargetWidth($preferredResponsive, 1280);
		if (null !== $bestPreferred) {
			return $this->variantDescriptor($bestPreferred);
		}

		if (in_array(strtolower(trim($asset->getMimeType())), self::PREFERRED_SOCIAL_MIMES, true)) {
			return [
				'key' => 'original',
				'width' => $asset->getWidth(),
				'height' => $asset->getHeight(),
				'checksum' => $asset->getChecksum(),
			];
		}

		if (null !== $previewWebp) {
			return $this->variantDescriptor($previewWebp);
		}

		$bestWebp = $this->pickClosestToTargetWidth($webpResponsive, 1280);
		if (null !== $bestWebp) {
			return $this->variantDescriptor($bestWebp);
		}

		return [
			'key' => 'original',
			'width' => $asset->getWidth(),
			'height' => $asset->getHeight(),
			'checksum' => $asset->getChecksum(),
		];
	}

	/**
	 * @param list<DigitalAssetVariant> $variants
	 */
	private function pickClosestToTargetWidth(array $variants, int $targetWidth): ?DigitalAssetVariant
	{
		if ([] === $variants) {
			return null;
		}

		$best = null;
		$bestDistance = PHP_INT_MAX;
		foreach ($variants as $variant) {
			$width = $variant->getWidth();
			if (null === $width || $width < 1) {
				continue;
			}
			$distance = abs($width - $targetWidth);
			if (
				null === $best ||
				$distance < $bestDistance ||
				($distance === $bestDistance && $width > (int) $best->getWidth())
			) {
				$best = $variant;
				$bestDistance = $distance;
			}
		}

		return $best;
	}

	/** @return array{key: string, width: ?int, height: ?int, checksum: ?string} */
	private function variantDescriptor(DigitalAssetVariant $variant): array
	{
		return [
			'key' => $variant->getKey(),
			'width' => $variant->getWidth(),
			'height' => $variant->getHeight(),
			'checksum' => $variant->getChecksum(),
		];
	}

	private function resolveAssetDefaultAlt(AbstractDigitalAsset $asset): string
	{
		$property = $asset->getProperties()->get('default_alt');
		if (null === $property) {
			return '';
		}

		$localized = $property->getLocalizedValue();
		if (null !== $localized) {
			$resolved = $this->localizedProperties?->resolve($asset, $property);
			if (null !== $resolved) {
				if (is_string($resolved->value)) {
					return trim($resolved->value);
				}
				if (is_array($resolved->value)) {
					return trim(implode('', array_map(static fn (array $segment): string => $segment['text'], $resolved->value)));
				}
			}

			$translations = $localized->getTranslations();
			$firstLocale = array_key_first($translations);

			return null !== $firstLocale ? trim($translations[$firstLocale]) : '';
		}

		$raw = $property->getValue();

		return is_string($raw) ? trim($raw) : '';
	}

	private function currentSite(): ?Site
	{
		try {
			return SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @param array<string, mixed> $pageSettings
	 * @param array<string, mixed> $openGraph
	 * @param array<string, mixed> $structuredDataSettings
	 * @param array<string, mixed> $kgSettings
	 * @param array<string, mixed> $breadcrumbSettings
	 * @param list<int>            $objectTermIds
	 *
	 * @return list<array<string,mixed>>
	 */
	private function buildStructuredData(
		string $pageTitle,
		string $description,
		string $siteName,
		string $pageUrl,
		string $canonicalUrl,
		?Site $site,
		?DbObject $object,
		?Template $template,
		array $pageSettings,
		array $openGraph,
		?string $locale,
		array $structuredDataSettings,
		array $kgSettings = [],
		array $breadcrumbSettings = [],
		array $objectTermIds = [],
	): array {
		$siteRoot = $this->siteRoot($pageUrl);
		if ('' === $siteName || '' === $siteRoot) {
			return [];
		}

		$kgBuilder = $this->knowledgeGraph ?? new KnowledgeGraphBuilder();
		$base = $kgBuilder->buildBaseGraph($siteRoot, $siteName, $kgSettings, $site, $object, $objectTermIds);
		$organizationId = $base['entityId'];
		$websiteId = $base['websiteId'];
		$graph = $base['nodes'];

		if ('' !== trim($pageTitle) && '' !== $canonicalUrl) {
			$bcResolver = $this->breadcrumbs ?? new BreadcrumbTrailResolver();
			$trail = $bcResolver->resolve(
				$site,
				$object,
				$siteRoot,
				$siteName,
				$pageTitle,
				$canonicalUrl,
				$breadcrumbSettings,
				$this->pageValue($pageSettings, 'iikiti_content_optimization_breadcrumb_title'),
			);
			$items = [];
			foreach ($trail as $idx => $crumb) {
				$items[] = [
					'@type' => 'ListItem',
					'position' => $idx + 1,
					'name' => $crumb['label'],
					'item' => $crumb['url'],
				];
			}
			$graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
		}

		if (null !== $site && null !== $this->structuredDataProviders && '' !== $canonicalUrl) {
			$context = new StructuredDataContext(
				site: $site,
				object: $object,
				template: $template,
				pageTitle: $pageTitle,
				description: $description,
				pageUrl: $pageUrl,
				canonicalUrl: $canonicalUrl,
				siteName: $siteName,
				siteRoot: $siteRoot,
				organizationId: $organizationId,
				websiteId: $websiteId,
				pageSettings: $pageSettings,
				openGraph: $openGraph,
				locale: $locale,
				structuredDataSettings: $structuredDataSettings,
			);
			foreach ($this->structuredDataProviders->resolveNodes($context, [$organizationId, $websiteId]) as $node) {
				$graph[] = $node;
			}
		}

		return [['@context' => 'https://schema.org', '@graph' => $graph]];
	}

	private function siteRoot(string $pageUrl): string
	{
		$origin = UriHelper::extractOrigin($pageUrl, ['http', 'https']);

		return null !== $origin ? $origin.'/' : '';
	}

	/** @param array<string, string|array<string, mixed>> $page */
	private function pageValue(array $page, string $key): string
	{
		$value = $page[$key] ?? '';

		return is_string($value) ? $value : '';
	}

	private function stringValue(mixed $value): string
	{
		return is_string($value) ? $value : '';
	}

	private function inherit(string $value, string $fallback): string
	{
		return '' !== $value ? $value : $fallback;
	}

	private function resolveTitleTemplate(string $template, string $pageTitle, string $siteName): string
	{
		if ('' === trim($template)) {
			return $pageTitle;
		}

		$title = trim(strtr($template, ['{pageTitle}' => $pageTitle, '{siteName}' => $siteName]));

		return '' !== $title ? $title : $pageTitle;
	}

	private function resolveUrl(string $url, string $pageUrl): string
	{
		if ('' === $url || !str_starts_with($url, '/')) {
			return $url;
		}

		return UriHelper::resolveRelativeUrl($url, $pageUrl) ?? $url;
	}
}
