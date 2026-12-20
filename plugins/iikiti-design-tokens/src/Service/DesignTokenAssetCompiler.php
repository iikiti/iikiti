<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\Font\SelfHostedFontCatalogInterface;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Model\ResolvedDesignTokens;
use iikiti\Extension\DesignTokens\Target\DesignTokenTargetInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Compiles resolved per-site design tokens into content-hashed external CSS
 * assets under `public/build/design-tokens/site-<id>.<8hex>.css`.
 */
final class DesignTokenAssetCompiler implements ResetInterface
{
	public const string PUBLIC_PREFIX = '/build/design-tokens/';
	private const int RETAIN_REVISIONS = 2;

	private readonly string $outputDir;

	/** @var array<int, array{href: string, hash: string, path: string, verifiedFontFaces: list<array<string, mixed>>, typographyFonts?: list<string>}|null> */
	private array $inRequestCache = [];

	/**
	 * @param iterable<DesignTokenTargetInterface> $targets
	 */
	public function __construct(
		private readonly DesignTokenResolver $resolver,
		#[AutowireIterator('iikiti.design_tokens.target')]
		private readonly iterable $targets,
		private readonly ?DigitalAssetRepository $assets = null,
		private readonly ?LoggerInterface $logger = null,
		#[Autowire('%kernel.project_dir%')]
		string $projectDir = '',
		?string $outputDirOverride = null,
		#[Autowire(service: 'cache.app')]
		private readonly ?CacheItemPoolInterface $cachePool = null,
		private readonly ?DatabaseCacheManager $cacheManager = null,
		private readonly ?SelfHostedFontCatalogInterface $fontCatalog = null,
	) {
		$this->outputDir = $outputDirOverride ??
			('' !== $projectDir ? rtrim($projectDir, '/').'/public/build/design-tokens' : sys_get_temp_dir().'/iikiti-design-tokens');
	}

	/**
	 * Hot-path render resolver: uses in-request memoization + generation-keyed
	 * shared cache so steady-state public requests perform zero DB queries,
	 * zero `glob()`, and zero CSS recompilation.
	 *
	 * @return array{href: string, hash: string, path: string, verifiedFontFaces: list<array<string, mixed>>, typographyFonts?: list<string>}|null
	 */
	public function resolveForRender(Site $site): ?array
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return null;
		}

		if (array_key_exists($siteId, $this->inRequestCache)) {
			return $this->inRequestCache[$siteId];
		}

		$cacheKey = $this->buildCacheKey($siteId);
		if (null !== $this->cachePool) {
			try {
				$item = $this->cachePool->getItem($cacheKey);
				if ($item->isHit()) {
					$cached = $item->get();
					if (is_array($cached) && ($cached['none'] ?? false) === true) {
						return $this->inRequestCache[$siteId] = null;
					}
					if (is_array($cached) && is_string($cached['path'] ?? null) && is_file($cached['path'])) {
						/** @var array{href: string, hash: string, path: string, verifiedFontFaces: list<array<string, mixed>>} $cached */
						return $this->inRequestCache[$siteId] = $cached;
					}
				}
			} catch (\Throwable) {
				// Fall through to compilation on cache pool error.
			}
		}

		$compiled = $this->compileForSite($site, allowCleanup: false);
		$this->inRequestCache[$siteId] = $compiled;

		if (null !== $this->cachePool) {
			try {
				$item = $this->cachePool->getItem($cacheKey);
				$item->set(null === $compiled ? ['none' => true] : $compiled);
				$item->expiresAfter($this->cacheManager?->getBootstrapTtl() ?? 300);
				$this->cachePool->save($item);
			} catch (\Throwable) {
				// Non-fatal cache write error.
			}
		}

		return $compiled;
	}

	/**
	 * Read-only lookup for GET /api/admin/design-tokens (no filesystem writes).
	 */
	public function getExistingHrefForSite(Site $site): ?string
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return null;
		}

		$resolved = $this->resolver->resolveForSite($site, strictPaletteRefs: false);
		if (!$resolved->hasCustomOverrides) {
			return null;
		}

		$rendered = $this->renderCss($site, $resolved);
		$filename = sprintf('site-%d.%s.css', $siteId, $rendered['hash']);

		return is_file($this->outputDir.'/'.$filename) ? self::PUBLIC_PREFIX.$filename : null;
	}

	/**
	 * Renders CSS string for a Site without writing to disk (used for previews).
	 *
	 * @return array{css: string, hash: string, verifiedFontFaces: list<array<string, mixed>>, typographyFonts: list<string>}
	 */
	public function renderCss(Site $site, ?ResolvedDesignTokens $resolved = null): array
	{
		$resolved ??= $this->resolver->resolveForSite($site, strictPaletteRefs: false);
		$verifiedFonts = $this->filterVerifiedFontsForSite($resolved->fontFaces, $site);

		$chunks = [];
		foreach ($this->targets as $target) {
			if ($target->supportsSite($site)) {
				$chunk = $target->compile($resolved, $site, $verifiedFonts);
				if ('' !== $chunk) {
					$chunks[] = $chunk;
				}
			}
		}

		$css = implode('', $chunks);
		$this->assertSafeCssOutput($css);

		$typographyFonts = [];
		$typo = is_array($resolved->tokens['typography'] ?? null) ? $resolved->tokens['typography'] : [];
		foreach (['font_sans', 'font_serif', 'font_mono'] as $fontKey) {
			$val = $typo[$fontKey] ?? null;
			if (is_array($val) && is_string($val[0] ?? null) && '' !== trim($val[0])) {
				$typographyFonts[] = trim($val[0]);
			}
		}

		return [
			'css' => $css,
			'hash' => substr(hash('sha256', $css), 0, 8),
			'verifiedFontFaces' => $verifiedFonts,
			'typographyFonts' => array_values(array_unique($typographyFonts)),
		];
	}

	/**
	 * Compiles and atomically writes the site's content-hashed CSS file.
	 * Returns null if the site has no active custom token sets (defaults only)
	 * or if the output directory is not writable (fail-safe).
	 *
	 * @return array{href: string, hash: string, path: string, verifiedFontFaces: list<array<string, mixed>>, typographyFonts: list<string>}|null
	 */
	public function compileForSite(Site $site, bool $allowCleanup = true): ?array
	{
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			return null;
		}

		$resolved = $this->resolver->resolveForSite($site, strictPaletteRefs: false);
		if (!$resolved->hasCustomOverrides) {
			if ($allowCleanup) {
				$this->removeAllFilesForSite($siteId);
			}
			unset($this->inRequestCache[$siteId]);

			return null;
		}

		$rendered = $this->renderCss($site, $resolved);
		$filename = sprintf('site-%d.%s.css', $siteId, $rendered['hash']);
		$targetPath = $this->outputDir.'/'.$filename;
		$href = self::PUBLIC_PREFIX.$filename;

		if (!is_file($targetPath)) {
			if (!$this->atomicWrite($targetPath, $rendered['css'])) {
				return null;
			}
			if ($allowCleanup) {
				$this->pruneStaleFiles($siteId, $filename);
			}
		}

		$result = [
			'href' => $href,
			'hash' => $rendered['hash'],
			'path' => $targetPath,
			'verifiedFontFaces' => $rendered['verifiedFontFaces'],
			'typographyFonts' => $rendered['typographyFonts'],
		];
		$this->inRequestCache[$siteId] = $result;

		return $result;
	}

	#[\Override]
	public function reset(): void
	{
		$this->inRequestCache = [];
	}

	/**
	 * Batch-loads and re-verifies every DAM font asset against the target Site
	 * at compile time so revoked grants, private toggles, or expired licenses
	 * fail closed with zero N+1 queries.
	 *
	 * @param list<array<string, mixed>> $fontFaces
	 *
	 * @return list<array<string, mixed>>
	 */
	private function filterVerifiedFontsForSite(array $fontFaces, Site $site): array
	{
		if ([] === $fontFaces || null === $this->assets) {
			return [];
		}

		$assetIds = [];
		foreach ($fontFaces as $face) {
			$id = (int) ($face['assetId'] ?? 0);
			if ($id > 0) {
				$assetIds[] = $id;
			}
		}
		if ([] === $assetIds) {
			return [];
		}

		$loaded = $this->assets->findAccessibleToSiteByIds($assetIds, $site);
		$byId = [];
		foreach ($loaded as $asset) {
			$byId[(int) ($asset->getId() ?? 0)] = $asset;
		}

		$verified = [];
		foreach ($fontFaces as $face) {
			$familyName = (string) ($face['family'] ?? '');
			if (null !== $this->fontCatalog && '' !== $familyName && $this->fontCatalog->managesFamily($familyName, $site)) {
				// Delegated to iikiti-fonts for dynamic subsetting & preload emission.
				continue;
			}
			$assetId = (int) ($face['assetId'] ?? 0);
			$asset = $byId[$assetId] ?? null;
			if (!$asset instanceof AbstractDigitalAsset) {
				continue;
			}
			if ($asset->isEffectivelyPrivate() || !$asset->grantsAccessTo($site)) {
				continue;
			}
			if ('font/woff2' !== strtolower(trim((string) $asset->getMimeType()))) {
				continue;
			}
			$face['publicToken'] = $asset->getPublicToken();
			$verified[] = $face;
		}

		return $verified;
	}

	private function buildCacheKey(int $siteId): string
	{
		$dtGen = $this->cacheManager?->getGeneration(DesignTokenSet::class) ?? 0;
		$sgGen = $this->cacheManager?->getGeneration(SiteGroup::class) ?? 0;
		$fontVer = null !== $this->fontCatalog ? $this->fontCatalog->getCatalogVersion() : '0';

		return sprintf('design_tokens.compiled.%d.%d.%d.%s', $siteId, $dtGen, $sgGen, $fontVer);
	}

	private function atomicWrite(string $targetPath, string $css): bool
	{
		if (!is_dir($this->outputDir) && !@mkdir($this->outputDir, 0o755, true) && !is_dir($this->outputDir)) {
			$this->logger?->warning('Design tokens output directory is not writable.', ['dir' => $this->outputDir]);

			return false;
		}

		$tmp = $this->outputDir.'/.dt-'.bin2hex(random_bytes(8)).'.tmp';
		$handle = @fopen($tmp, 'xb');
		if (false === $handle) {
			$this->logger?->warning('Failed to create temporary file for design tokens CSS.', ['dir' => $this->outputDir]);

			return false;
		}

		$written = @fwrite($handle, $css);
		@fclose($handle);
		if (false === $written || $written !== strlen($css)) {
			@unlink($tmp);
			$this->logger?->warning('Failed to write design tokens CSS.', ['path' => $targetPath]);

			return false;
		}

		@chmod($tmp, 0o644);
		if (!@rename($tmp, $targetPath)) {
			@unlink($tmp);
			$this->logger?->warning('Failed to atomically move design tokens CSS into place.', ['path' => $targetPath]);

			return false;
		}

		return true;
	}

	private function pruneStaleFiles(int $siteId, string $keepFilename): void
	{
		$files = glob(sprintf('%s/site-%d.*.css', $this->outputDir, $siteId));
		if (!is_array($files) || count($files) <= self::RETAIN_REVISIONS) {
			return;
		}

		$others = array_values(array_filter(
			$files,
			static fn (string $f): bool => basename($f) !== $keepFilename,
		));
		usort($others, static fn (string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));

		// Always reserve 1 slot for $keepFilename; keep at most RETAIN_REVISIONS - 1 older files.
		$maxOthers = max(0, self::RETAIN_REVISIONS - 1);
		foreach (array_slice($others, $maxOthers) as $stale) {
			@unlink($stale);
		}
	}

	private function removeAllFilesForSite(int $siteId): void
	{
		$files = glob(sprintf('%s/site-%d.*.css', $this->outputDir, $siteId));
		if (!is_array($files)) {
			return;
		}
		foreach ($files as $file) {
			@unlink($file);
		}
	}

	private function assertSafeCssOutput(string $css): void
	{
		if (1 === preg_match('/<\/\s*(?:style|script)|@import\b|javascript:/i', $css)) {
			throw new \RuntimeException('Compiled design tokens CSS failed output safety guard.');
		}
	}
}
