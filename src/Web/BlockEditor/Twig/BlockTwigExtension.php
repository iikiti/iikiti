<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Twig;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\LocalizedPropertyResolver;
use iikiti\CMS\Web\BlockEditor\Embed\EmbedResolverInterface;
use iikiti\CMS\Web\BlockEditor\Media\AssetRenderResolver;
use iikiti\CMS\Web\BlockEditor\Query\QueryDefinition;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Render\RenderCacheTagCollector;
use iikiti\CMS\Web\Icon\FontIconSetInterface;
use iikiti\CMS\Web\Icon\IconFontAssets;
use iikiti\CMS\Web\Icon\IconResolver;
use iikiti\CMS\Web\Navigation\NavigationMenuResolver;
use iikiti\CMS\Web\Navigation\ResolvedNavigationMenu;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;

/**
 * Twig helpers for rendering blocks in theme/layout templates:
 * - `iikiti_embed(url, options)`        -> resolved embed HTML (cached, allowlisted)
 * - `iikiti_query(definition)`          -> list of result rows for a query block
 * - `iikiti_region(id, role, name, allowed, html)` -> region wrapper markup
 * - `iikiti_icon(name, renderer, ...)`  -> icon block markup (svg; unknown -> empty)
 * - `iikiti_asset_media(source, options, prefetched)` -> responsive DAM `<picture>` descriptor
 */
final class BlockTwigExtension
{
	/** Renderers an icon block may choose. Anything else renders nothing. */
	public const ICON_RENDERERS = ['svg', 'font'];

	public function __construct(
		private readonly ?EmbedResolverInterface $embedResolver,
		private readonly QueryExecutor $queryExecutor,
		private readonly IconResolver $iconResolver,
		private readonly IconFontAssets $iconFontAssets,
		private readonly ?LocalizedPropertyResolver $localizedProperties = null,
		private readonly ?AssetRenderResolver $assetRenderResolver = null,
		private readonly ?NavigationMenuResolver $navigationMenuResolver = null,
		private readonly ?RequestCacheTagCollector $requestCacheTags = null,
		private readonly ?Security $security = null,
		private readonly ?RequestStack $requestStack = null,
	) {
	}

	/**
	 * Resolves a DAM asset reference or legacy image URL into a responsive
	 * `<picture>` / `<img>` descriptor.
	 *
	 * @param array<string,mixed>            $options
	 * @param array<int,array<string,mixed>> $prefetched
	 *
	 * @return array<string,mixed>|null
	 */
	#[AsTwigFunction('iikiti_asset_media')]
	public function renderAssetMedia(
		mixed $source,
		array $options = [],
		array $prefetched = [],
		?Site $site = null,
		bool $includePrivate = false,
	): ?array {
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$resolver = $this->assetRenderResolver ?? new AssetRenderResolver();

		return $resolver->resolveForRender($source, $options, $prefetched, $resolvedSite, $includePrivate);
	}

	#[AsTwigFunction('iikiti_localized_property')]
	public function localizedProperty(DbObject $object, string $propertyName): mixed
	{
		$property = $object->getProperties()->get($propertyName);
		if (null === $property || $property->isSecret()) {
			return null;
		}

		$localized = $property->getLocalizedValue();
		if (null === $localized || null === $this->localizedProperties) {
			return $property->getValue();
		}

		$resolved = $this->localizedProperties->resolve($object, $property);
		if (null !== $resolved?->locale && is_string($resolved->value)) {
			return [['text' => $resolved->value, 'locale' => $resolved->locale->getTag()]];
		}

		return $resolved?->value;
	}

	/**
	 * Icon block output. The name and renderer are validated against the icon set
	 * and an allowlist; an unknown value yields an empty string, never raw input.
	 */
	#[AsTwigFunction('iikiti_icon', isSafe: ['html'])]
	public function icon(string $name, ?string $renderer = null, ?int $size = null, ?string $color = null, ?float $strokeWidth = null): string
	{
		// Twig passes null for omitted arguments; fall back to the same defaults
		// as IconSet::svg() rather than failing the whole template.
		$renderer ??= 'svg';
		if (!in_array($renderer, self::ICON_RENDERERS, true)) {
			return '';
		}

		$resolved = $this->iconResolver->resolve($name);
		if (null === $resolved) {
			return '';
		}

		if ('font' === $renderer) {
			// Only font-backed bundled sets have font glyphs; admin sets fall through to nothing.
			$glyph = $resolved['set']->glyph($resolved['name']);
			$fontFamily = $resolved['set'] instanceof FontIconSetInterface ? $resolved['set']->fontFamily() : null;
			if (null === $glyph || null === $fontFamily || '' === trim($fontFamily)) {
				return '';
			}
			// The layout links the font stylesheet only when this is set.
			$this->iconFontAssets->markUsed();

			return sprintf(
				// The wrapper names the set's font family directly so the glyph renders
				// wherever it appears (public page or canvas) without a separate class map.
				'<span class="iikiti-icon-font" data-icon="%s" aria-hidden="true" style="font-family:%s;font-style:normal;line-height:1;">%s</span>',
				htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
				htmlspecialchars($fontFamily, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
				$glyph,
			);
		}

		return $resolved['set']->svg($resolved['name'], $size, $color ?? 'currentColor', $strokeWidth ?? 2.0) ?? '';
	}

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $options
	 */
	#[AsTwigFunction('iikiti_embed', needsContext: true, isSafe: ['html'])]
	public function embed(array $context, string $url, array $options = []): string
	{
		$prefetched = $context['iikiti_prefetched_embeds'][$url] ?? null;
		if ([] === $options && is_string($prefetched)) {
			return $prefetched;
		}
		if (null === $this->embedResolver) {
			return '';
		}

		return $this->embedResolver->resolve($url, $options);
	}

	/**
	 * @param array<string,mixed> $definition
	 *
	 * @return list<array<string,mixed>>
	 */
	#[AsTwigFunction('iikiti_query')]
	public function query(array $definition): array
	{
		$siteId = null;
		if (SiteRegistry::hasCurrent()) {
			$siteId = (int) SiteRegistry::getCurrent()->getId();
		}

		return $this->queryExecutor->execute(QueryDefinition::fromArray($definition), $siteId);
	}

	/**
	 * @param list<string> $allowedTypes
	 */
	#[AsTwigFunction('iikiti_region', needsEnvironment: true, isSafe: ['html'])]
	public function region(
		Environment $twig,
		string $id,
		string $role,
		string $name,
		array $allowedTypes = [],
		string $html = '',
	): string {
		$classes = ['iikiti-region', 'iikiti-region--'.$this->sanitize($id)];
		if ('' !== $role) {
			$classes[] = 'iikiti-region--role-'.$this->sanitize($role);
		}

		$attributes = 'class="'.htmlspecialchars(implode(' ', $classes), ENT_QUOTES).'"';

		$canEdit = $twig->getGlobals()['iikiti_can_edit'] ?? false;

		if (true === $canEdit) {
			$attributes .= ' data-component="BlockEditorComponent"';
			$attributes .= ' data-region-id="'.htmlspecialchars($id, ENT_QUOTES).'"';
			$attributes .= ' data-region-role="'.htmlspecialchars($role, ENT_QUOTES).'"';
			$attributes .= ' data-region-name="'.htmlspecialchars($name, ENT_QUOTES).'"';
			$attributes .= ' data-allowed-types="'.
				htmlspecialchars(implode(',', $allowedTypes), ENT_QUOTES).'"';
		}

		return '<section '.$attributes.'>'.$html.'</section>';
	}

	/**
	 * Resolves a navigation menu by slug or location, recording cache tags and
	 * personalization flags on both the active fragment collector and request collector.
	 *
	 * @param array<string,mixed> $twigContext
	 * @param array<string,mixed> $options
	 */
	#[AsTwigFunction('iikiti_menu', needsContext: true)]
	public function navigationMenu(array $twigContext, string $identifier, array $options = []): ?ResolvedNavigationMenu
	{
		if (null === $this->navigationMenuResolver || '' === trim($identifier)) {
			return null;
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$request = $this->requestStack?->getCurrentRequest();
		$user = $this->security?->getUser();
		$authenticatedUser = $user instanceof User ? $user : null;

		$by = strtolower(trim((string) ($options['by'] ?? 'auto')));
		$locale = is_string($options['locale'] ?? null) && '' !== trim($options['locale']) ?
			trim($options['locale']) :
			$request?->getLocale();
		$currentPath = is_string($options['currentPath'] ?? null) ?
			$options['currentPath'] :
			$request?->getPathInfo();
		$maxDepth = isset($options['maxDepth']) && is_numeric($options['maxDepth']) ?
			(int) $options['maxDepth'] :
			null;
		$publicOnly = (bool) ($options['publicOnly'] ?? false);

		$resolved = match ($by) {
			'slug' => $this->navigationMenuResolver->resolveBySlug($identifier, $site, $locale, $authenticatedUser, $currentPath, $maxDepth, $publicOnly),
			'location' => $this->navigationMenuResolver->resolveByLocation($identifier, $site, $locale, $authenticatedUser, $currentPath, $maxDepth, $publicOnly),
			default => $this->navigationMenuResolver->resolveBySlug($identifier, $site, $locale, $authenticatedUser, $currentPath, $maxDepth, $publicOnly) ??
				$this->navigationMenuResolver->resolveByLocation($identifier, $site, $locale, $authenticatedUser, $currentPath, $maxDepth, $publicOnly),
		};

		if (null === $resolved) {
			return null;
		}

		$renderCache = $twigContext['render_cache'] ?? null;
		if ($renderCache instanceof RenderCacheTagCollector) {
			foreach ($resolved->cacheTags as $tag) {
				$renderCache->add($tag);
			}
			if ($resolved->isPersonalized) {
				$renderCache->markUncacheable('personalized-navigation-menu');
			}
		}
		if (null !== $this->requestCacheTags) {
			foreach ($resolved->cacheTags as $tag) {
				$this->requestCacheTags->add($tag);
			}
			if ($resolved->isPersonalized) {
				$this->requestCacheTags->markUncacheable('personalized-navigation-menu');
			}
		}

		return $resolved;
	}

	/**
	 * Renders a navigation menu directly using the core `blocks/navigation.twig` template.
	 *
	 * @param array<string,mixed> $twigContext
	 * @param array<string,mixed> $options
	 */
	#[AsTwigFunction('iikiti_render_menu', needsContext: true, needsEnvironment: true, isSafe: ['html'])]
	public function renderNavigationMenu(Environment $twig, array $twigContext, string $identifier, array $options = []): string
	{
		$by = strtolower(trim((string) ($options['by'] ?? 'slug')));
		$content = [
			'menuSlug' => 'location' === $by ? '' : $identifier,
			'location' => 'location' === $by ? $identifier : '',
			'orientation' => $options['orientation'] ?? 'horizontal',
			'maxDepth' => $options['maxDepth'] ?? 4,
			'ariaLabel' => $options['ariaLabel'] ?? '',
			'showIcons' => (bool) ($options['showIcons'] ?? false),
		];

		return $twig->render('blocks/navigation.twig', [
			'content' => $content,
			'editor_mode' => false,
			'render_cache' => $twigContext['render_cache'] ?? null,
		]);
	}

	private function sanitize(string $value): string
	{
		return (string) preg_replace('/[^a-z0-9_-]/i', '-', $value);
	}
}
