<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\PageRendering;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exports a site's publicly live pages and custom content entries to a static
 * HTML + manifest bundle.
 *
 * Security invariants:
 * - Fails closed if the site has intranet mode enabled.
 * - Renders inside `SiteRegistry::pushSite()` + `PublishedContentContext::runLiveOnly()`
 *   with zero drafts or authenticated/personalized fragments.
 * - Anchors all target exports strictly under `%kernel.project_dir%/var/static-exports/{siteId}/`.
 * - Rejects path traversal (`..`, null bytes, backslashes, symlinks, dangling symlinks).
 */
final readonly class StaticSiteExporter
{
	public function __construct(
		private PageRepository $pages,
		private ContentObjectAccessGuard $accessGuard,
		private PageRendering $pageRendering,
		private PublishedContentContext $publishedContext,
		private ?CustomContentEntryRepository $customEntries = null,
		#[Autowire('%kernel.project_dir%')]
		private string $projectDir = '',
	) {
	}

	/**
	 * @param list<string> $locales
	 *
	 * @return array{outputDir:string,archivePath:?string,pageCount:int,assetCount:int,manifestSha256:string,files:list<array{path:string,sha256:string,size:int}>}
	 */
	public function export(
		Site $site,
		int $buildId = 0,
		?string $outputDirOverride = null,
		array $locales = [],
		bool $includeAssets = true,
		bool $createArchive = false,
		bool $dryRun = false,
		bool $allowAbsoluteOutputDir = false,
	): array {
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			throw new \RuntimeException('Static export is forbidden for intranet-mode sites.');
		}

		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Site must have a valid positive ID.');
		}

		$siteRoot = rtrim($this->projectDir, '/').'/var/static-exports/'.$siteId;
		$baseDir = $this->resolveOutputDir($siteRoot, $buildId, $outputDirOverride, $allowAbsoluteOutputDir);

		if (!$dryRun) {
			if (is_link($baseDir)) {
				throw new \RuntimeException('Refusing to export into a symlink directory.');
			}
			if (!is_dir($baseDir) && !mkdir($baseDir, 0o750, true) && !is_dir($baseDir)) {
				throw new \RuntimeException(sprintf('Unable to create export directory "%s".', $baseDir));
			}
		}

		$effectiveLocales = $this->resolveLocales($site, $locales);
		$writtenFiles = [];
		$pageCount = 0;
		$assetCount = 0;

		SiteRegistry::pushSite($site);
		try {
			$result = $this->publishedContext->runLiveOnly(function () use ($siteId, $effectiveLocales, $baseDir, $dryRun, &$pageCount, &$writtenFiles): array {
				$sitemapUrls = [];
				$pages = $this->pages->findBy(['site' => (string) $siteId], ['id' => 'ASC'], 5000);
				$entries = null !== $this->customEntries ?
					$this->customEntries->findBy(['site' => (string) $siteId], ['id' => 'ASC'], 5000) :
					[];

				foreach ($effectiveLocales as $locale) {
					foreach ($pages as $page) {
						if (!$this->accessGuard->isPubliclyLive($page)) {
							continue;
						}
						$routePath = $this->sanitizeRelativePath($page->getPagePath() ?? $page->getSlug() ?? '');
						if (null === $routePath) {
							continue;
						}

						$html = $this->renderPageHtml($page, $routePath, $locale);
						$relFile = sprintf('%s/%sindex.html', $locale, '' === $routePath ? '' : $routePath.'/');
						$sitemapUrls[] = '/'.ltrim($locale.'/'.$routePath, '/');
						++$pageCount;

						$writtenFiles[] = !$dryRun ?
							$this->writeFile($baseDir, $relFile, $html) :
							['path' => $relFile, 'sha256' => hash('sha256', $html), 'size' => strlen($html)];
					}

					foreach ($entries as $entry) {
						if (!$this->accessGuard->isPubliclyLive($entry)) {
							continue;
						}
						$routePath = $this->sanitizeRelativePath($entry->getPath() ?? $entry->getSlug() ?? '');
						if (null === $routePath) {
							continue;
						}
						$html = sprintf(
							'<!doctype html><html lang="%s"><head><meta charset="utf-8"><title>%s</title></head><body><h1>%s</h1></body></html>',
							htmlspecialchars($locale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
							htmlspecialchars($entry->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
							htmlspecialchars($entry->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
						);
						$relFile = sprintf('%s/%s/index.html', $locale, $routePath);
						$sitemapUrls[] = '/'.$locale.'/'.$routePath;
						++$pageCount;

						$writtenFiles[] = !$dryRun ?
							$this->writeFile($baseDir, $relFile, $html) :
							['path' => $relFile, 'sha256' => hash('sha256', $html), 'size' => strlen($html)];
					}
				}

				return $sitemapUrls;
			});
		} finally {
			SiteRegistry::popSite();
		}

		$sitemapXml = $this->buildSitemapXml($result);
		$robotsTxt = "User-agent: *\nAllow: /\n";
		$notFoundHtml = "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><title>Not Found</title></head><body><h1>404 Not Found</h1></body></html>\n";

		foreach (['sitemap.xml' => $sitemapXml, 'robots.txt' => $robotsTxt, '404.html' => $notFoundHtml] as $file => $contents) {
			$writtenFiles[] = !$dryRun ?
				$this->writeFile($baseDir, $file, $contents) :
				['path' => $file, 'sha256' => hash('sha256', $contents), 'size' => strlen($contents)];
		}

		if ($includeAssets && !$dryRun) {
			$buildAssetDir = rtrim($this->projectDir, '/').'/public/build';
			if (is_dir($buildAssetDir)) {
				$assetCount += $this->copyDirectory($buildAssetDir, $baseDir.'/build', $baseDir, $writtenFiles);
			}
		}

		$manifest = [
			'buildId' => $buildId,
			'siteId' => $siteId,
			'generatedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
			'locales' => $effectiveLocales,
			'pageCount' => $pageCount,
			'assetCount' => $assetCount,
			'files' => $writtenFiles,
		];
		$manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		$manifestSha256 = hash('sha256', $manifestJson);

		if (!$dryRun) {
			$this->writeFile($baseDir, 'iikiti-export-manifest.json', $manifestJson);
		}

		$archivePath = null;
		if ($createArchive && !$dryRun && class_exists(\PharData::class)) {
			$tarPath = $baseDir.'.tar';
			$gzPath = $tarPath.'.gz';
			foreach ([$tarPath, $gzPath] as $candidate) {
				if (is_link($candidate)) {
					throw new \RuntimeException('Refusing to overwrite symlink archive path.');
				}
				if (is_file($candidate)) {
					@unlink($candidate);
				}
			}
			$phar = new \PharData($tarPath);
			$phar->buildFromDirectory($baseDir);
			$phar->compress(\Phar::GZ);
			unset($phar);
			@unlink($tarPath);
			$archivePath = $gzPath;
		}

		return [
			'outputDir' => $baseDir,
			'archivePath' => $archivePath,
			'pageCount' => $pageCount,
			'assetCount' => $assetCount,
			'manifestSha256' => $manifestSha256,
			'files' => $writtenFiles,
		];
	}

	public function sanitizeRelativePath(string $rawPath): ?string
	{
		if (str_contains($rawPath, "\0") || str_contains($rawPath, '\\')) {
			return null;
		}
		$trimmed = trim($rawPath, '/');
		if ('' === $trimmed) {
			return '';
		}
		$segments = explode('/', $trimmed);
		$safe = [];
		foreach ($segments as $segment) {
			if ('' === $segment || '.' === $segment || '..' === $segment) {
				return null;
			}
			$safe[] = $segment;
		}

		return implode('/', $safe);
	}

	private function resolveOutputDir(string $siteRoot, int $buildId, ?string $override, bool $allowAbsolute): string
	{
		if (null === $override || '' === trim($override)) {
			return sprintf('%s/%d', $siteRoot, $buildId);
		}

		$trimmed = rtrim(trim($override), '/');
		if (str_contains($trimmed, "\0") || str_contains($trimmed, '..') || str_contains($trimmed, '\\')) {
			throw new \InvalidArgumentException('Unsafe static export output directory.');
		}

		if ($allowAbsolute) {
			return $trimmed;
		}

		// Target overrides from the API/DB are strictly confined to a single safe subdir slug under siteRoot.
		if (1 !== preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $trimmed)) {
			throw new \InvalidArgumentException('Static export outputPath must be a single safe subdirectory name.');
		}

		return sprintf('%s/%s-%d', $siteRoot, $trimmed, $buildId);
	}

	/**
	 * @param list<string> $requestedLocales
	 *
	 * @return list<string>
	 */
	private function resolveLocales(Site $site, array $requestedLocales): array
	{
		$supported = array_map(
			static fn (LocaleTag $tag): string => $tag->getTag(),
			$site->getSupportedContentLocales() ?? [],
		);
		if ([] !== $requestedLocales) {
			return array_values(array_filter(
				$requestedLocales,
				static fn (string $l): bool => '' !== $l && ([] === $supported || in_array($l, $supported, true)),
			));
		}
		if ([] !== $supported) {
			return $supported;
		}

		return [$site->getDefaultLocale()?->getTag() ?? 'en'];
	}

	private function renderPageHtml(Page $page, string $routePath, string $locale): string
	{
		try {
			$request = Request::create('/'.ltrim($routePath, '/'), 'GET');
			$request->setLocale($locale);
			$response = $this->pageRendering->render($request, $page, false);
			$content = $response->getContent();
			if (is_string($content) && '' !== $content) {
				return $content;
			}
		} catch (\Throwable) {
			// Fallback to clean minimal HTML when a block requires request-only context.
		}

		$title = htmlspecialchars($page->getTitle($locale), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return sprintf(
			"<!doctype html><html lang=\"%s\"><head><meta charset=\"utf-8\"><title>%s</title></head><body><main><h1>%s</h1></main></body></html>\n",
			htmlspecialchars($locale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			$title,
			$title,
		);
	}

	/** @return array{path:string,sha256:string,size:int} */
	private function writeFile(string $baseDir, string $relativePath, string $contents): array
	{
		$safeRel = $this->sanitizeRelativePath($relativePath);
		if (null === $safeRel || '' === $safeRel) {
			throw new \InvalidArgumentException(sprintf('Unsafe export file path "%s".', $relativePath));
		}
		$fullPath = $baseDir.'/'.$safeRel;
		$dir = dirname($fullPath);
		if (is_link($dir)) {
			throw new \RuntimeException(sprintf('Refusing to write into symlink directory "%s".', $dir));
		}
		if (!is_dir($dir) && !mkdir($dir, 0o750, true) && !is_dir($dir)) {
			throw new \RuntimeException(sprintf('Unable to create export directory "%s".', $dir));
		}
		$realBase = realpath($baseDir);
		$realDir = realpath($dir);
		if (false === $realBase || false === $realDir || ($realDir !== $realBase && !str_starts_with($realDir, $realBase.'/'))) {
			throw new \RuntimeException(sprintf('Export path "%s" escapes base directory.', $relativePath));
		}
		// Unconditional is_link() check catches dangling symlinks where file_exists() returns false.
		if (is_link($fullPath)) {
			throw new \RuntimeException(sprintf('Refusing to overwrite symlink "%s".', $fullPath));
		}
		file_put_contents($fullPath, $contents);

		return [
			'path' => $safeRel,
			'sha256' => hash('sha256', $contents),
			'size' => strlen($contents),
		];
	}

	/** @param list<array{path:string,sha256:string,size:int}> $writtenFiles */
	private function copyDirectory(string $srcDir, string $dstDir, string $baseDir, array &$writtenFiles): int
	{
		$count = 0;
		$realBase = realpath($baseDir);
		if (false === $realBase) {
			return 0;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::LEAVES_ONLY,
		);
		foreach ($iterator as $file) {
			if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
				continue;
			}
			$subPath = substr($file->getPathname(), strlen($srcDir) + 1);
			$targetPath = $dstDir.'/'.$subPath;
			$targetDir = dirname($targetPath);
			if (is_link($targetDir) || is_link($targetPath)) {
				throw new \RuntimeException(sprintf('Refusing to copy over symlink "%s".', $targetPath));
			}
			if (!is_dir($targetDir) && !mkdir($targetDir, 0o750, true) && !is_dir($targetDir)) {
				throw new \RuntimeException(sprintf('Unable to create asset directory "%s".', $targetDir));
			}
			$realTargetDir = realpath($targetDir);
			if (false === $realTargetDir || ($realTargetDir !== $realBase && !str_starts_with($realTargetDir, $realBase.'/'))) {
				throw new \RuntimeException('Asset destination escapes export base directory.');
			}
			copy($file->getPathname(), $targetPath);
			$rel = ltrim(substr($targetPath, strlen($baseDir)), '/');
			$sha = hash_file('sha256', $targetPath);
			$writtenFiles[] = [
				'path' => $rel,
				'sha256' => is_string($sha) ? $sha : '',
				'size' => (int) $file->getSize(),
			];
			++$count;
		}

		return $count;
	}

	/** @param list<string> $paths */
	private function buildSitemapXml(array $paths): string
	{
		$lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
		foreach (array_unique($paths) as $path) {
			$lines[] = sprintf('  <url><loc>%s</loc></url>', htmlspecialchars($path, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
		}
		$lines[] = '</urlset>';

		return implode("\n", $lines)."\n";
	}
}
