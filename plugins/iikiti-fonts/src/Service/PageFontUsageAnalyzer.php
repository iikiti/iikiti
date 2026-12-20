<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use Symfony\Component\HttpFoundation\Request;

/**
 * Determines which self-hosted font families and variants are actually used
 * on a rendered page and builds minimal `@font-face` CSS + `<link rel="preload">`
 * hints (maximum 2 preloads per page).
 */
final readonly class PageFontUsageAnalyzer
{
	public const int MAX_PRELOADS = 2;

	public function __construct(
		private FontFamilyRepository $repository,
		private FontStylesheetCompiler $stylesheetCompiler,
		private PageGlyphSubsetter $pageGlyphSubsetter,
		private ?ProfilerTimer $timer = null,
	) {
	}

	/**
	 * Builds `<link rel="preload">` and `<link rel="stylesheet">` HTML tags for `<head>`.
	 *
	 * @param array<string, mixed>     $state
	 * @param (\Closure():string)|null $htmlProvider Lazy provider for composed HTML
	 */
	public function renderHeadHtml(
		Request $request,
		?Site $site,
		bool $editorMode,
		array $state,
		?\Closure $htmlProvider,
	): ?string {
		$run = fn (): ?string => $this->doRenderHeadHtml($request, $site, $editorMode, $state, $htmlProvider);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.fonts.analyze', $run, 'iikiti.render') :
			$run();
	}

	/**
	 * Compiles an editor-mode stylesheet covering all active site fonts so
	 * switching fonts in the Block Editor sidebar previews immediately.
	 */
	public function compileEditorStylesheetHref(?Site $site): ?string
	{
		$families = $this->repository->getEffectiveSnapshotsForSite($site);
		if ([] === $families) {
			return null;
		}

		$css = '';
		foreach ($families as $family) {
			$css .= $this->buildFamilyCss($family, requestedVariants: null, pageExactTokens: []);
		}

		return $this->stylesheetCompiler->compile($css);
	}

	/**
	 * @param array<string, mixed>     $state
	 * @param (\Closure():string)|null $htmlProvider
	 */
	private function doRenderHeadHtml(
		Request $request,
		?Site $site,
		bool $editorMode,
		array $state,
		?\Closure $htmlProvider,
	): ?string {
		$families = $this->repository->getEffectiveSnapshotsForSite($site);
		if ([] === $families) {
			return null;
		}

		if ($editorMode) {
			$href = $this->compileEditorStylesheetHref($site);

			return null !== $href ?
				sprintf('<link rel="stylesheet" href="%s">', htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) :
				null;
		}

		$usage = $this->collectUsage($state);
		if ([] === $usage) {
			return null;
		}

		$isPreview = null !== ($state['preview_context'] ?? null);
		$isAuthenticated = null !== ($state['config'] ?? null);
		$queryString = $request->getQueryString();
		$allowPageExact = null !== $htmlProvider &&
			!$isPreview &&
			!$isAuthenticated &&
			(null === $queryString || '' === $queryString);
		$codepoints = null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;

		$css = '';
		$preloadTokens = [];

		foreach ($families as $family) {
			$familyName = (string) ($family['familyName'] ?? '');
			$normName = strtolower(trim($familyName));
			if ('' === $normName || !isset($usage[$normName])) {
				continue;
			}

			$requested = $usage[$normName];
			$pageExactTokens = [];
			$subsetMode = (string) ($family['subsetMode'] ?? FontFamily::SUBSET_UNICODE_RANGE);

			if (FontFamily::SUBSET_PAGE_EXACT === $subsetMode && $allowPageExact) {
				$codepoints ??= $this->pageGlyphSubsetter->extractCodepointsFromHtml($htmlProvider());
				$familyId = (int) ($family['id'] ?? 0);
				foreach ($this->selectVariants($family, $requested) as $variant) {
					$variantId = (string) ($variant['id'] ?? '');
					$token = $this->pageGlyphSubsetter->resolveOrEnqueue($siteId, $familyId, $variant, $codepoints);
					if (null !== $token && '' !== $variantId) {
						$pageExactTokens[$variantId] = $token;
					}
				}
			}

			$css .= $this->buildFamilyCss($family, $requested, $pageExactTokens);

			if (count($preloadTokens) < self::MAX_PRELOADS) {
				foreach ($this->selectVariants($family, $requested) as $variant) {
					if (!((bool) ($variant['preload'] ?? false))) {
						continue;
					}
					$preloadToken = $this->pickPreloadToken($variant, $subsetMode, $pageExactTokens);
					if (null !== $preloadToken && !in_array($preloadToken, $preloadTokens, true)) {
						$preloadTokens[] = $preloadToken;
						if (count($preloadTokens) >= self::MAX_PRELOADS) {
							break;
						}
					}
				}
			}
		}

		if ('' === $css) {
			return null;
		}

		$href = $this->stylesheetCompiler->compile($css);
		if (null === $href) {
			return null;
		}

		$tags = [];
		foreach ($preloadTokens as $token) {
			$tags[] = sprintf(
				'<link rel="preload" as="font" type="font/woff2" href="/plugin-assets/iikiti-fonts/f/%s.woff2" crossorigin>',
				$token,
			);
		}
		$tags[] = sprintf(
			'<link rel="stylesheet" href="%s">',
			htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
		);

		return implode("\n", $tags);
	}

	/**
	 * Collects referenced font family names (lowercased) mapped to requested
	 * weight/style filters (empty array = match default 400/700 or variable).
	 *
	 * @param array<string, mixed> $state
	 *
	 * @return array<string, array{all:bool,weights:array<string,bool>,styles:array<string,bool>}>
	 */
	public function collectUsage(array $state): array
	{
		$usage = [];

		$addFamily = static function (string $rawFamily, ?string $weight = null, ?string $style = null) use (&$usage): void {
			foreach (explode(',', $rawFamily) as $part) {
				$clean = strtolower(trim($part, " \t\n\r\0\x0B\"'"));
				if ('' === $clean || str_starts_with($clean, 'var(')) {
					continue;
				}
				$usage[$clean] ??= ['all' => false, 'weights' => [], 'styles' => []];
				if (null === $weight && null === $style) {
					$usage[$clean]['all'] = true;
				}
				if (null !== $weight && '' !== $weight) {
					$usage[$clean]['weights'][$weight] = true;
				}
				if (null !== $style && '' !== $style) {
					$usage[$clean]['styles'][strtolower($style)] = true;
				}
			}
		};

		// 1. Scan block region trees across all responsive style layers.
		$regionTrees = is_array($state['region_trees'] ?? null) ? $state['region_trees'] : [];
		foreach ($regionTrees as $nodes) {
			if (is_array($nodes)) {
				$this->scanNodes($nodes, $addFamily);
			}
		}

		// 1b. Scan page dynamicBlocks and prefetched synced components.
		$renderContext = $state['render_context'] ?? null;
		if (is_object($renderContext)) {
			if (isset($renderContext->dynamicBlocks) && is_array($renderContext->dynamicBlocks)) {
				foreach ($renderContext->dynamicBlocks as $nodes) {
					if (is_array($nodes)) {
						$this->scanNodes($nodes, $addFamily);
					}
				}
			}
			if (isset($renderContext->prefetchedSyncedComponents) && is_array($renderContext->prefetchedSyncedComponents)) {
				foreach ($renderContext->prefetchedSyncedComponents as $component) {
					if (is_array($component) && is_array($component['nodes'] ?? null)) {
						$this->scanNodes($component['nodes'], $addFamily);
					}
				}
			}
		}

		// 2. Scan collected custom CSS for `font-family:` declarations.
		$customCss = $state['custom_css'] ?? null;
		if (is_object($customCss) && method_exists($customCss, 'fragments')) {
			/** @var list<array{css?:string}> $fragments */
			$fragments = $customCss->fragments(false);
			foreach ($fragments as $fragment) {
				$cssText = $fragment['css'] ?? '';
				if (preg_match_all('/font-family\s*:\s*([^;{}]+)/i', $cssText, $matches) > 0) {
					foreach ($matches[1] as $value) {
						$addFamily($value);
					}
				}
			}
		}

		// 3. Inspect any font token summary injected into render state by design tokens.
		if (is_array($state['design_token_fonts'] ?? null)) {
			foreach ($state['design_token_fonts'] as $fontName) {
				if (is_string($fontName)) {
					$addFamily($fontName);
				}
			}
		}

		return $usage;
	}

	/**
	 * @param array<mixed>                             $nodes
	 * @param callable(string, ?string, ?string): void $addFamily
	 */
	private function scanNodes(array $nodes, callable $addFamily): void
	{
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$style = is_array($node['style'] ?? null) ? $node['style'] : [];
			foreach ($style as $layer) {
				if (!is_array($layer)) {
					continue;
				}
				$family = $layer['fontFamily'] ?? null;
				if (is_string($family) && '' !== trim($family)) {
					$weight = isset($layer['fontWeight']) && (is_string($layer['fontWeight']) || is_numeric($layer['fontWeight'])) ? (string) $layer['fontWeight'] : null;
					$fontStyle = is_string($layer['fontStyle'] ?? null) ? $layer['fontStyle'] : null;
					$addFamily($family, $weight, $fontStyle);
				}
				$layerCss = $layer['customCss'] ?? null;
				if (is_string($layerCss) && preg_match_all('/font-family\s*:\s*([^;{}]+)/i', $layerCss, $matches) > 0) {
					foreach ($matches[1] as $value) {
						$addFamily($value, null, null);
					}
				}
			}
			if (is_array($node['children'] ?? null)) {
				$this->scanNodes($node['children'], $addFamily);
			}
		}
	}

	/**
	 * @param array<string, mixed>                                                      $family
	 * @param array{all:bool,weights:array<string,bool>,styles:array<string,bool>}|null $requested
	 *
	 * @return list<array<string, mixed>>
	 */
	private function selectVariants(array $family, ?array $requested): array
	{
		$variants = is_array($family['variants'] ?? null) ? $family['variants'] : [];
		if (null === $requested || $requested['all'] || ([] === $requested['weights'] && [] === $requested['styles'])) {
			/** @var list<array<string, mixed>> $variants */
			return array_values(array_filter($variants, 'is_array'));
		}

		$matched = [];
		foreach ($variants as $variant) {
			if (!is_array($variant)) {
				continue;
			}
			if ((bool) ($variant['isVariable'] ?? false)) {
				$matched[] = $variant;
				continue;
			}
			$vWeight = (string) ($variant['weight'] ?? '400');
			$vStyle = strtolower((string) ($variant['style'] ?? 'normal'));
			$weightOk = [] === $requested['weights'] || isset($requested['weights'][$vWeight]) || '400' === $vWeight || '700' === $vWeight;
			$styleOk = [] === $requested['styles'] || isset($requested['styles'][$vStyle]) || 'normal' === $vStyle;
			if ($weightOk && $styleOk) {
				$matched[] = $variant;
			}
		}

		if ([] !== $matched) {
			return $matched;
		}

		/** @var list<array<string, mixed>> $fallback */
		$fallback = array_values(array_filter($variants, 'is_array'));

		return $fallback;
	}

	/**
	 * @param array<string, mixed>                                                      $family
	 * @param array{all:bool,weights:array<string,bool>,styles:array<string,bool>}|null $requestedVariants
	 * @param array<string, string>                                                     $pageExactTokens
	 */
	private function buildFamilyCss(array $family, ?array $requestedVariants, array $pageExactTokens): string
	{
		$familyName = (string) preg_replace('/[^A-Za-z0-9 _-]/', '', (string) ($family['familyName'] ?? ''));
		if ('' === $familyName) {
			return '';
		}
		$display = (string) ($family['fontDisplay'] ?? 'swap');
		if (!in_array($display, FontFamily::ALLOWED_DISPLAY_MODES, true)) {
			$display = 'swap';
		}
		$subsetMode = (string) ($family['subsetMode'] ?? FontFamily::SUBSET_UNICODE_RANGE);

		$css = '';
		foreach ($this->selectVariants($family, $requestedVariants) as $variant) {
			$variantId = (string) ($variant['id'] ?? '');
			$weight = (string) ($variant['weight'] ?? '400');
			if (1 !== preg_match('/^(?:[1-9]\d{0,2}|1000)(?: (?:[1-9]\d{0,2}|1000))?$/D', $weight)) {
				$weight = '400';
			}
			$style = strtolower((string) ($variant['style'] ?? 'normal'));
			if (!in_array($style, FontFamily::ALLOWED_STYLES, true)) {
				$style = 'normal';
			}
			$stretch = (string) ($variant['stretch'] ?? '100%');
			if (1 !== preg_match('/^\d{1,3}(?:\.\d+)?%(?: \d{1,3}(?:\.\d+)?%)?$/D', $stretch)) {
				$stretch = '100%';
			}

			// 1. Exact per-page subset if ready.
			if (isset($pageExactTokens[$variantId])) {
				$css .= sprintf(
					"@font-face{font-family:'%s';src:url('/plugin-assets/iikiti-fonts/f/%s.woff2') format('woff2');font-weight:%s;font-style:%s;font-stretch:%s;font-display:%s;}",
					$familyName,
					$pageExactTokens[$variantId],
					$weight,
					$style,
					$stretch,
					$display,
				);
				continue;
			}

			// 2. Pre-split unicode-range chunks (for unicode_range and page_exact cold fallback).
			$subsets = is_array($variant['subsets'] ?? null) ? $variant['subsets'] : [];
			if (FontFamily::SUBSET_FULL !== $subsetMode && [] !== $subsets) {
				foreach ($subsets as $subset) {
					if (!is_array($subset)) {
						continue;
					}
					$subToken = (string) ($subset['token'] ?? '');
					$range = (string) ($subset['unicodeRange'] ?? '');
					if (
						1 !== preg_match('/^[a-f0-9]{64}$/D', $subToken) ||
						1 !== preg_match('/^U\+[0-9A-Fa-f]{1,6}(?:-[0-9A-Fa-f]{1,6}|\?+)?(?:,\s*U\+[0-9A-Fa-f]{1,6}(?:-[0-9A-Fa-f]{1,6}|\?+)?)*$/D', $range)
					) {
						continue;
					}
					$css .= sprintf(
						"@font-face{font-family:'%s';src:url('/plugin-assets/iikiti-fonts/f/%s.woff2') format('woff2');font-weight:%s;font-style:%s;font-stretch:%s;font-display:%s;unicode-range:%s;}",
						$familyName,
						$subToken,
						$weight,
						$style,
						$stretch,
						$display,
						$range,
					);
				}
				continue;
			}

			// 3. Full normalized WOFF2 fallback.
			$fullToken = (string) ($variant['fullToken'] ?? '');
			if (1 === preg_match('/^[a-f0-9]{64}$/D', $fullToken)) {
				$css .= sprintf(
					"@font-face{font-family:'%s';src:url('/plugin-assets/iikiti-fonts/f/%s.woff2') format('woff2');font-weight:%s;font-style:%s;font-stretch:%s;font-display:%s;}",
					$familyName,
					$fullToken,
					$weight,
					$style,
					$stretch,
					$display,
				);
			}
		}

		return $css;
	}

	/**
	 * @param array<string, mixed>  $variant
	 * @param array<string, string> $pageExactTokens
	 */
	private function pickPreloadToken(array $variant, string $subsetMode, array $pageExactTokens): ?string
	{
		$variantId = (string) ($variant['id'] ?? '');
		if (isset($pageExactTokens[$variantId])) {
			return $pageExactTokens[$variantId];
		}

		$subsets = is_array($variant['subsets'] ?? null) ? $variant['subsets'] : [];
		if (FontFamily::SUBSET_FULL !== $subsetMode && [] !== $subsets) {
			foreach ($subsets as $subset) {
				if (is_array($subset) && 'latin' === ($subset['name'] ?? '') && is_string($subset['token'] ?? null) && 1 === preg_match('/^[a-f0-9]{64}$/D', $subset['token'])) {
					return $subset['token'];
				}
			}
			$first = $subsets[0] ?? null;
			if (is_array($first) && is_string($first['token'] ?? null) && 1 === preg_match('/^[a-f0-9]{64}$/D', $first['token'])) {
				return $first['token'];
			}
		}

		$fullToken = (string) ($variant['fullToken'] ?? '');

		return 1 === preg_match('/^[a-f0-9]{64}$/D', $fullToken) ? $fullToken : null;
	}
}
