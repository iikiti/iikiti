<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;

/**
 * Generates curated `/llms.txt` and `/llms-full.txt` Markdown documents for a
 * site, enforcing intranet mode, robots/X-Robots-Tag noindex, canonical
 * self-matching, per-page opt-out, public field allowlisting, and size budgets.
 */
final class LlmsDocumentGenerator
{
	private const MAX_INDEX_ENTRIES = 5_000;
	private const MAX_FULL_DOCUMENT_BYTES = 2_097_152; // 2 MiB
	private const BATCH_SIZE = 500;

	/** Public content field types safe to include in `/llms-full.txt` (excludes `email`, secrets, relations, etc.). */
	private const ALLOWED_PUBLIC_FIELD_TYPES = ['text', 'string', 'textarea', 'richtext', 'markdown', 'number', 'integer', 'decimal', 'date', 'datetime', 'select'];

	private readonly PageSeoSettingsNormalizer $pageSeoNormalizer;
	private readonly LlmsMarkdownExtractor $extractor;

	public function __construct(
		private readonly PageRepository $pages,
		private readonly EditorSettingsManager $editorSettings,
		private readonly ?CustomContentEntryRepository $customEntries = null,
		private readonly ?ContentTypeDefinitionRepository $contentTypes = null,
		?PageSeoSettingsNormalizer $pageSeoNormalizer = null,
		?LlmsMarkdownExtractor $extractor = null,
	) {
		$this->pageSeoNormalizer = $pageSeoNormalizer ?? new PageSeoSettingsNormalizer();
		$this->extractor = $extractor ?? new LlmsMarkdownExtractor();
	}

	/**
	 * @param array<string, mixed>   $effectiveSettings
	 * @param callable(string): bool $hasNoindexHeader
	 *
	 * @return array{body:string,contentType:string}
	 */
	public function generate(
		Site $site,
		string $origin,
		array $effectiveSettings,
		bool $full,
		bool $unconditionalNoindex,
		callable $hasNoindexHeader,
	): array {
		$preferredLocale = $this->siteDefaultLocale($site);
		$siteName = $this->siteName($site, $preferredLocale);
		$llmsConfig = is_array($effectiveSettings['llms'] ?? null) ? $effectiveSettings['llms'] : [];
		$seoConfig = is_array($effectiveSettings['seo'] ?? null) ? $effectiveSettings['seo'] : [];
		$summary = is_string($llmsConfig['summary'] ?? null) && '' !== trim($llmsConfig['summary']) ?
			trim($llmsConfig['summary']) :
			(is_string($seoConfig['defaultDescription'] ?? null) ? trim($seoConfig['defaultDescription']) : '');

		$defaultIndex = 'noindex' === ($seoConfig['defaultRobots']['index'] ?? null) ? 'noindex' : 'index';
		$maxEntries = $full ?
			max(1, min(500, is_int($llmsConfig['maxFullEntries'] ?? null) ? $llmsConfig['maxFullEntries'] : 100)) :
			self::MAX_INDEX_ENTRIES;

		$sections = [];
		$totalCount = 0;

		if (!$unconditionalNoindex) {
			$isIntranet = IntranetSiteConfig::fromSite($site)->isIntranetMode();
			$siteId = (int) ($site->getId() ?? 0);

			$pageEntries = [];
			if (!$isIntranet) {
				$homeSettings = $this->editorSettings->publishedSettings($site);
				$homeEntry = $this->evaluateEntry(
					url: $origin.'/',
					origin: $origin,
					title: 'Home',
					defaultIndex: $defaultIndex,
					pageSettings: $homeSettings,
					hasNoindexHeader: $hasNoindexHeader,
					body: '',
				);
				if (null !== $homeEntry) {
					$pageEntries[] = $homeEntry;
					++$totalCount;
				}
			}

			$afterId = 0;
			do {
				$batch = $this->pages->findPublicDiscoveryBatchForSite($siteId, $afterId, self::BATCH_SIZE, !$isIntranet, $full);
				foreach ($batch as $row) {
					$afterId = max($afterId, $row['id']);
					if ($totalCount >= $maxEntries) {
						break 2;
					}
					$path = $row['path'];
					if (!is_string($path) || !$this->isSafeMarkdownPath($path)) {
						continue;
					}
					$title = $this->extractor->unwrapLocalizedValue($row['title'], $preferredLocale);
					if ('' === $title) {
						$title = $path;
					}
					$body = $full ?
						$this->extractor->extractFromBlocks($row['blocks'], $row['localizedBlocks'], $preferredLocale) :
						'';
					$entry = $this->evaluateEntry(
						url: $origin.'/'.ltrim($path, '/'),
						origin: $origin,
						title: $title,
						defaultIndex: $defaultIndex,
						pageSettings: $row['settings'],
						hasNoindexHeader: $hasNoindexHeader,
						body: $body,
					);
					if (null !== $entry) {
						$pageEntries[] = $entry;
						++$totalCount;
					}
				}
				$batchCount = count($batch);
			} while (self::BATCH_SIZE === $batchCount && $totalCount < $maxEntries);

			if ([] !== $pageEntries) {
				$sections['Pages'] = $pageEntries;
			}

			if ($totalCount < $maxEntries && null !== $this->customEntries && null !== $this->contentTypes) {
				$this->collectCustomContentEntries(
					$sections,
					$totalCount,
					$maxEntries,
					$siteId,
					$origin,
					$defaultIndex,
					$isIntranet,
					$full,
					$preferredLocale,
					$hasNoindexHeader,
				);
			}
		}

		$markdown = $full ?
			$this->renderFullMarkdown($siteName, $summary, $sections) :
			$this->renderIndexMarkdown($siteName, $summary, $sections);

		$customIntro = is_string($effectiveSettings['llms']['customIntroMarkdown'] ?? null)
			? trim(str_replace(["\r\n", "\r"], "\n", $effectiveSettings['llms']['customIntroMarkdown']))
			: '';
		if ('' !== $customIntro) {
			$markdown = preg_replace_callback(
				'/^(# [^\n]+\n(?:\n> [^\n]+\n)?)/',
				static fn (array $m): string => $m[1]."\n".$customIntro."\n",
				$markdown,
				1,
			) ?? $markdown;
		}

		$customSections = is_string($effectiveSettings['llms']['customSectionsMarkdown'] ?? null)
			? trim(str_replace(["\r\n", "\r"], "\n", $effectiveSettings['llms']['customSectionsMarkdown']))
			: '';
		if ('' !== $customSections) {
			$markdown = rtrim($markdown)."\n\n".$customSections."\n";
		}

		return ['body' => $markdown, 'contentType' => 'text/markdown; charset=UTF-8'];
	}

	/**
	 * @param array<string, list<array{title:string,url:string,description:string,body:string}>> $sections
	 * @param callable(string): bool                                                             $hasNoindexHeader
	 */
	private function collectCustomContentEntries(
		array &$sections,
		int &$totalCount,
		int $maxEntries,
		int $siteId,
		string $origin,
		string $defaultIndex,
		bool $isIntranet,
		bool $full,
		?string $preferredLocale,
		callable $hasNoindexHeader,
	): void {
		$definitions = $this->contentTypes?->findAvailableForSite($siteId) ?? [];
		/** @var array<string, array{label:string,allowedFields:array<string,string>}> $publicTypes */
		$publicTypes = [];
		$allAllowedProps = [];

		foreach ($definitions as $def) {
			if (!$def->hasPublicRoutes()) {
				continue;
			}
			$slug = $def->getSlug();
			if ('' === $slug) {
				continue;
			}
			$allowedFields = [];
			foreach ($def->getFieldSchema() as $fieldDef) {
				$name = is_string($fieldDef['name'] ?? null) ? trim($fieldDef['name']) : '';
				$type = is_string($fieldDef['type'] ?? null) ? strtolower(trim($fieldDef['type'])) : '';
				if ('' === $name || !in_array($type, self::ALLOWED_PUBLIC_FIELD_TYPES, true)) {
					continue;
				}
				$label = is_string($fieldDef['label'] ?? null) && '' !== trim($fieldDef['label']) ? trim($fieldDef['label']) : $name;
				$allowedFields[$name] = $label;
				$allAllowedProps[] = $name;
			}
			$sectionLabel = trim($def->getPluralLabel());
			if ('' === $sectionLabel) {
				$sectionLabel = '' !== trim($def->getLabel()) ? trim($def->getLabel()) : ucfirst($slug);
			}
			$publicTypes[$slug] = [
				'label' => $sectionLabel,
				'allowedFields' => $allowedFields,
			];
		}

		if ([] === $publicTypes || null === $this->customEntries) {
			return;
		}

		$allAllowedProps = array_values(array_unique($allAllowedProps));
		$afterId = 0;
		do {
			$batch = $this->customEntries->findPublicDiscoveryBatchForSite(
				$siteId,
				$afterId,
				self::BATCH_SIZE,
				!$isIntranet,
				$full ? $allAllowedProps : [],
				$full,
			);
			foreach ($batch as $row) {
				$afterId = max($afterId, $row['id']);
				if ($totalCount >= $maxEntries) {
					break 2;
				}
				$typeSlug = $row['contentTypeSlug'];
				if (!isset($publicTypes[$typeSlug])) {
					continue;
				}
				$path = $row['path'];
				if (!$this->isSafeMarkdownPath($path)) {
					continue;
				}
				$title = $this->extractor->unwrapLocalizedValue($row['title'], $preferredLocale);
				if ('' === $title) {
					$title = $path;
				}
				$body = '';
				if ($full) {
					$blockMd = $this->extractor->extractFromBlocks($row['blocks'], $row['localizedBlocks'], $preferredLocale);
					$propMd = $this->extractor->extractFromEntryProperties($row['properties'], $publicTypes[$typeSlug]['allowedFields'], $preferredLocale);
					$body = trim(implode("\n\n", array_filter([$propMd, $blockMd], static fn (string $s): bool => '' !== $s)));
				}
				$entry = $this->evaluateEntry(
					url: $origin.'/'.ltrim($path, '/'),
					origin: $origin,
					title: $title,
					defaultIndex: $defaultIndex,
					pageSettings: $row['settings'],
					hasNoindexHeader: $hasNoindexHeader,
					body: $body,
				);
				if (null !== $entry) {
					$sectionName = $publicTypes[$typeSlug]['label'];
					$sections[$sectionName][] = $entry;
					++$totalCount;
				}
			}
			$batchCount = count($batch);
		} while (self::BATCH_SIZE === $batchCount && $totalCount < $maxEntries);
	}

	/**
	 * @param array<string, mixed>   $pageSettings
	 * @param callable(string): bool $hasNoindexHeader
	 *
	 * @return array{title:string,url:string,description:string,body:string}|null
	 */
	private function evaluateEntry(
		string $url,
		string $origin,
		string $title,
		string $defaultIndex,
		array $pageSettings,
		callable $hasNoindexHeader,
		string $body,
	): ?array {
		try {
			$normalized = $this->pageSeoNormalizer->normalize($pageSettings, strictCatalog: false);
		} catch (\InvalidArgumentException) {
			return null;
		}

		if ('exclude' === ($normalized['iikiti_content_optimization_llms_exclude'] ?? '')) {
			return null;
		}

		$pageIndex = $normalized['iikiti_content_optimization_robots_index'] ?? '';
		$effectiveIndex = is_string($pageIndex) && '' !== $pageIndex ? $pageIndex : $defaultIndex;
		if ('index' !== $effectiveIndex) {
			return null;
		}

		$customCanonical = $normalized['iikiti_content_optimization_canonical_url'] ?? '';
		if (is_string($customCanonical) && '' !== $customCanonical) {
			$resolvedCanonical = str_starts_with($customCanonical, '/') ? $origin.$customCanonical : $customCanonical;
			if ($resolvedCanonical !== $url) {
				return null;
			}
		}

		if ($hasNoindexHeader($url)) {
			return null;
		}

		$seoTitle = is_string($normalized['iikiti_content_optimization_title'] ?? null) ? trim($normalized['iikiti_content_optimization_title']) : '';
		$description = is_string($normalized['iikiti_content_optimization_description'] ?? null) ? trim($normalized['iikiti_content_optimization_description']) : '';

		return [
			'title' => '' !== $seoTitle ? $seoTitle : $title,
			'url' => $url,
			'description' => $description,
			'body' => $body,
		];
	}

	/**
	 * @param array<string, list<array{title:string,url:string,description:string,body:string}>> $sections
	 */
	private function renderIndexMarkdown(string $siteName, string $summary, array $sections): string
	{
		$lines = ['# '.$this->extractor->escapeInline($siteName), ''];
		if ('' !== $summary) {
			$lines[] = '> '.$this->extractor->escapeInline($summary);
			$lines[] = '';
		}

		foreach ($sections as $sectionName => $entries) {
			$lines[] = '## '.$this->extractor->escapeInline($sectionName);
			$lines[] = '';
			foreach ($entries as $entry) {
				$title = $this->extractor->escapeInline($entry['title']);
				$desc = $this->extractor->escapeInline($entry['description']);
				$line = sprintf('- [%s](%s)', '' !== $title ? $title : $entry['url'], $entry['url']);
				if ('' !== $desc) {
					$line .= ': '.$desc;
				}
				$lines[] = $line;
			}
			$lines[] = '';
		}

		return rtrim(implode("\n", $lines))."\n";
	}

	/**
	 * @param array<string, list<array{title:string,url:string,description:string,body:string}>> $sections
	 */
	private function renderFullMarkdown(string $siteName, string $summary, array $sections): string
	{
		$header = '# '.$this->extractor->escapeInline($siteName)."\n";
		if ('' !== $summary) {
			$header .= "\n> ".$this->extractor->escapeInline($summary)."\n";
		}

		$output = $header;
		foreach ($sections as $entries) {
			foreach ($entries as $entry) {
				$title = $this->extractor->escapeInline($entry['title']);
				$chunk = "\n---\n\n## ".('' !== $title ? $title : $entry['url'])."\n\nSource: ".$entry['url']."\n";
				if ('' !== $entry['description']) {
					$chunk .= "\n".$this->extractor->escapeInline($entry['description'])."\n";
				}
				if ('' !== $entry['body']) {
					$chunk .= "\n".$entry['body']."\n";
				}
				if (strlen($output) + strlen($chunk) > self::MAX_FULL_DOCUMENT_BYTES) {
					break 2;
				}
				$output .= $chunk;
			}
		}

		return rtrim($output)."\n";
	}

	private function isSafeMarkdownPath(string $rawPath): bool
	{
		$trimmed = ltrim($rawPath, '/');
		if ('' === $trimmed || 1 === preg_match('/[\s\x00-\x1F\x7F()\[\]]/u', $trimmed)) {
			return false;
		}
		if (1 === preg_match('#(?:^|/)\.\.?(?:/|$)#', $trimmed)) {
			return false;
		}

		return UriHelper::isSafeInternalPath('/'.$trimmed, allowQuery: false, allowFragment: false);
	}

	private function siteName(Site $site, ?string $preferredLocale): string
	{
		$rawName = $site->getProperties()->get('name')?->getValue();
		$name = $this->extractor->unwrapLocalizedValue($rawName, $preferredLocale);
		if ('' !== $name) {
			return $name;
		}
		$domain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();

		return is_string($domain) && '' !== trim($domain) ? trim($domain) : 'iikiti';
	}

	private function siteDefaultLocale(Site $site): ?string
	{
		$raw = $site->getProperties()->get('default_locale')?->getValue();

		return is_string($raw) && '' !== trim($raw) ? trim($raw) : null;
	}
}
