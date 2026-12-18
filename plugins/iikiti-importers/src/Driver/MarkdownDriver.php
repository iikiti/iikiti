<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Driver;

use iikiti\Extension\Importers\Dto\ImportInspectionResult;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use iikiti\Extension\Importers\Service\FrontmatterParser;
use iikiti\Extension\Importers\Service\ImportSourceIdMapper;

/**
 * Imports single `.md`/`.markdown` files or `.zip` archives containing Markdown
 * files with YAML frontmatter and co-located relative image assets.
 */
final readonly class MarkdownDriver implements ImporterDriverInterface
{
	private const int MAX_FILE_BYTES = 5_242_880; // 5 MiB

	public function __construct(
		private FrontmatterParser $frontmatterParser,
		private ImportSourceIdMapper $idMapper,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'markdown';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Markdown (Files & ZIP)';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Import single Markdown files or ZIP archives with YAML frontmatter, tags/categories, legacy redirect aliases, and co-located image assets.';
	}

	#[\Override]
	public function getSupportedInputModes(): array
	{
		return ['upload'];
	}

	#[\Override]
	public function getAcceptedExtensions(): array
	{
		return ['md', 'markdown', 'zip'];
	}

	#[\Override]
	public function getOptionSchema(): array
	{
		return [
			['key' => 'bodyMode', 'label' => 'Body conversion', 'type' => 'select', 'default' => 'blocks', 'options' => [
				['value' => 'blocks', 'label' => 'Structured blocks (headings, images, text)'],
				['value' => 'single_text', 'label' => 'Single text block'],
			]],
			['key' => 'downloadRemoteMedia', 'label' => 'Download remote HTTPS image URLs', 'type' => 'boolean', 'default' => false],
			['key' => 'createRedirects', 'label' => 'Generate 301 redirects for frontmatter aliases', 'type' => 'boolean', 'default' => true],
			['key' => 'defaultStatus', 'label' => 'Import status', 'type' => 'select', 'default' => 'source', 'options' => [
				['value' => 'source', 'label' => 'Respect frontmatter status/draft'],
				['value' => 'draft', 'label' => 'Force draft'],
				['value' => 'published', 'label' => 'Force published'],
			]],
		];
	}

	#[\Override]
	public function inspect(ImportSource $source, ImportOptions $options): ImportInspectionResult
	{
		$files = $this->locateMarkdownFiles($source);
		$fields = ['title' => true, 'slug' => true, 'body' => true, 'status' => true, 'date' => true];
		$taxCounts = [];
		$mediaPaths = [];
		$samples = [];

		foreach ($files as $entry) {
			$fileSize = @filesize($entry['absPath']);
			if (false === $fileSize || $fileSize > self::MAX_FILE_BYTES) {
				continue;
			}
			$raw = @file_get_contents($entry['absPath']);
			if (false === $raw) {
				continue;
			}
			$parsed = $this->frontmatterParser->parse($raw);
			foreach (array_keys($parsed['meta']) as $key) {
				$fields[$key] = true;
			}
			foreach ($this->extractStringList($parsed['meta']['categories'] ?? null) as $cat) {
				$taxCounts['categories'][$cat] = true;
			}
			foreach ($this->extractStringList($parsed['meta']['tags'] ?? null) as $tag) {
				$taxCounts['tags'][$tag] = true;
			}
			foreach ($this->extractMarkdownImages($parsed['body']) as $imgRef) {
				$mediaPaths[$imgRef] = true;
			}
			if (count($samples) < 5) {
				$samples[] = [
					'sourceType' => 'markdown',
					'sourceId' => $entry['relPath'],
					'title' => (string) ($parsed['meta']['title'] ?? pathinfo($entry['relPath'], PATHINFO_FILENAME)),
					'legacyPath' => is_string($parsed['meta']['path'] ?? null) ? $parsed['meta']['path'] : null,
				];
			}
		}

		$taxonomies = [];
		foreach ($taxCounts as $slug => $set) {
			$taxonomies[] = [
				'slug' => $slug,
				'label' => ucfirst($slug),
				'count' => count($set),
				'hierarchical' => 'categories' === $slug,
			];
		}

		return new ImportInspectionResult(
			sourceTypes: [[
				'sourceType' => 'markdown',
				'label' => 'Markdown documents',
				'count' => count($files),
				'fields' => array_keys($fields),
			]],
			taxonomies: $taxonomies,
			mediaCount: count($mediaPaths),
			samples: $samples,
		);
	}

	#[\Override]
	public function streamRecords(ImportSource $source, ImportMapping $mapping, ImportOptions $options): \Generator
	{
		$files = array_slice($this->locateMarkdownFiles($source), 0, $options->maxItems);
		$targetCfg = $mapping->targetFor('markdown');
		if (!$targetCfg['enabled']) {
			return;
		}

		$docs = [];
		$taxTerms = []; // taxSlug => [termSlug => name]
		$mediaItems = []; // resolvedKey => ['localPath' => ?string, 'remoteUrl' => ?string, 'sourceRef' => string, 'originalName' => string]

		foreach ($files as $entry) {
			$fileSize = @filesize($entry['absPath']);
			if (false === $fileSize || $fileSize > self::MAX_FILE_BYTES) {
				continue;
			}
			$raw = @file_get_contents($entry['absPath']);
			if (false === $raw) {
				continue;
			}
			$parsed = $this->frontmatterParser->parse($raw);
			$meta = $parsed['meta'];
			$body = $parsed['body'];

			$docTerms = [];
			foreach (['categories', 'tags'] as $taxSlug) {
				foreach ($this->extractStringList($meta[$taxSlug] ?? null) as $label) {
					$tSlug = $this->slugify($label);
					$taxTerms[$taxSlug][$tSlug] = $label;
					$docTerms[] = $taxSlug.':'.$tSlug;
				}
			}

			$docMediaIds = [];
			$mediaRefs = [];
			$docDir = dirname($entry['relPath']);
			foreach ($this->extractMarkdownImages($body) as $imgRef) {
				if (str_starts_with($imgRef, 'https://') || str_starts_with($imgRef, 'http://')) {
					if (!$options->downloadRemoteMedia) {
						continue;
					}
					$mediaId = $imgRef;
					$uri = \Uri\Rfc3986\Uri::parse($imgRef);
					$imgPath = null !== $uri && '' !== $uri->getPath() ? $uri->getPath() : 'image';
					$mediaItems[$mediaId] = [
						'localPath' => null,
						'remoteUrl' => $imgRef,
						'sourceRef' => $imgRef,
						'originalName' => basename($imgPath),
					];
					$docMediaIds[] = $mediaId;
					$mediaRefs[$mediaId] = $imgRef;
					continue;
				}

				$candidateRel = '.' === $docDir ? $imgRef : $docDir.'/'.$imgRef;
				$candidateRel = $this->normalizeRelativePath($candidateRel);
				$resolvedLocal = null !== $candidateRel ? $source->resolveLocalPath($candidateRel) : null;
				if (null === $resolvedLocal) {
					$resolvedLocal = $source->resolveLocalPath($imgRef);
				}
				if (null !== $resolvedLocal) {
					$mediaId = $candidateRel ?? $imgRef;
					$mediaItems[$mediaId] = [
						'localPath' => $resolvedLocal,
						'remoteUrl' => null,
						'sourceRef' => $imgRef,
						'originalName' => basename($resolvedLocal),
					];
					$docMediaIds[] = $mediaId;
					$mediaRefs[$mediaId] = $imgRef;
				}
			}

			$docs[] = [
				'relPath' => $entry['relPath'],
				'meta' => $meta,
				'body' => $body,
				'termSourceIds' => array_values(array_unique($docTerms)),
				'mediaIds' => array_values(array_unique($docMediaIds)),
				'mediaRefs' => $mediaRefs,
			];
		}

		// 1. Taxonomies & terms
		$enabledTaxonomies = [];
		foreach ($taxTerms as $taxSlug => $termsMap) {
			$taxCfg = $mapping->taxonomyFor($taxSlug);
			if (!$taxCfg['enabled']) {
				continue;
			}
			$enabledTaxonomies[$taxSlug] = $taxCfg;
			$taxKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY, $taxSlug);

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_TAXONOMY,
				sourceId: $taxSlug,
				messageKey: $taxKey,
				summary: sprintf('Ensure taxonomy "%s"', $taxCfg['label']),
				data: [
					'slug' => $taxCfg['targetSlug'],
					'label' => $taxCfg['label'],
					'hierarchical' => $taxCfg['hierarchical'],
					'objectTypes' => $taxCfg['objectTypes'],
				],
			);

			foreach ($termsMap as $tSlug => $label) {
				$termSourceId = $taxSlug.':'.$tSlug;
				yield new NormalizedImportRecord(
					kind: NormalizedImportRecord::KIND_TAXONOMY_TERM,
					sourceId: $termSourceId,
					messageKey: $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY_TERM, $termSourceId),
					summary: sprintf('Ensure term "%s" (%s)', $label, $taxSlug),
					data: [
						'taxonomySourceId' => $taxSlug,
						'taxonomySlug' => $taxCfg['targetSlug'],
						'name' => $label,
						'slug' => $tSlug,
						'parentSourceId' => null,
					],
					dependsOnKeys: [$taxKey],
				);
			}
		}

		// 2. Media
		$mediaKeyById = [];
		foreach ($mediaItems as $mediaId => $info) {
			$mediaKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_MEDIA, $mediaId);
			$mediaKeyById[$mediaId] = $mediaKey;

			$baseTitle = pathinfo($info['originalName'], PATHINFO_FILENAME);
			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_MEDIA,
				sourceId: $mediaId,
				messageKey: $mediaKey,
				summary: sprintf('Import media "%s"', $info['originalName']),
				data: [
					'title' => '' !== $baseTitle ? $baseTitle : 'Image',
					'localPath' => $info['localPath'],
					'originalName' => $info['originalName'],
					'remoteUrl' => $info['remoteUrl'],
					'sourceRef' => $info['sourceRef'],
				],
			);
		}

		// 3. Content & redirects
		foreach ($docs as $doc) {
			$meta = $doc['meta'];
			$baseName = pathinfo($doc['relPath'], PATHINFO_FILENAME);
			$title = is_string($meta['title'] ?? null) && '' !== trim($meta['title']) ? trim($meta['title']) : ucfirst(str_replace(['-', '_'], ' ', $baseName));
			$slug = is_string($meta['slug'] ?? null) && '' !== trim($meta['slug']) ? $this->slugify($meta['slug']) : $this->slugify($baseName);

			$isDraft = (bool) ($meta['draft'] ?? false) || 'draft' === strtolower((string) ($meta['status'] ?? ''));
			$status = match ($options->defaultStatus) {
				ImportOptions::STATUS_PUBLISHED => 'published',
				ImportOptions::STATUS_DRAFT => 'draft',
				default => $isDraft ? 'draft' : 'published',
			};

			$deps = [];
			$validTerms = [];
			foreach ($doc['termSourceIds'] as $tid) {
				$taxPrefix = explode(':', $tid, 2)[0];
				if (isset($enabledTaxonomies[$taxPrefix])) {
					$validTerms[] = $tid;
					$deps[] = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY_TERM, $tid);
				}
			}
			foreach ($doc['mediaIds'] as $mid) {
				if (isset($mediaKeyById[$mid])) {
					$deps[] = $mediaKeyById[$mid];
				}
			}

			$fields = ['title' => $title, 'slug' => $slug, 'body' => $doc['body']];
			foreach ($meta as $k => $v) {
				if (is_scalar($v)) {
					$fields[$k] = (string) $v;
				}
			}

			$contentKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_CONTENT, $doc['relPath']);
			$createdAt = is_string($meta['date'] ?? null) ? trim($meta['date']) : null;

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_CONTENT,
				sourceId: $doc['relPath'],
				messageKey: $contentKey,
				summary: sprintf('Import Markdown "%s"', $title),
				data: [
					'sourceType' => 'markdown',
					'targetType' => $targetCfg['targetType'],
					'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					'fieldMap' => $targetCfg['fields'],
					'upsertMatchProperty' => $targetCfg['upsertMatchProperty'],
					'title' => $title,
					'slug' => $slug,
					'bodyHtml' => $doc['body'],
					'bodyIsMarkdown' => true,
					'status' => $status,
					'createdAt' => $createdAt,
					'parentSourceId' => null,
					'termSourceIds' => $validTerms,
					'featuredMediaSourceId' => null,
					'mediaRefs' => $doc['mediaRefs'],
					'fields' => $fields,
					'legacyPath' => is_string($meta['path'] ?? null) ? $meta['path'] : null,
				],
				dependsOnKeys: array_values(array_unique($deps)),
			);

			if ($options->createRedirects) {
				$aliases = [
					...$this->extractStringList($meta['aliases'] ?? null),
					...$this->extractStringList($meta['redirect_from'] ?? null),
				];
				if (is_string($meta['path'] ?? null) && '' !== trim($meta['path'])) {
					$aliases[] = trim($meta['path']);
				}
				foreach (array_values(array_unique($aliases)) as $alias) {
					$redirKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_REDIRECT, $doc['relPath'].':'.$alias);
					yield new NormalizedImportRecord(
						kind: NormalizedImportRecord::KIND_REDIRECT,
						sourceId: $doc['relPath'].':'.$alias,
						messageKey: $redirKey,
						summary: sprintf('Redirect %s', $alias),
						data: [
							'oldPath' => $alias,
							'contentSourceId' => $doc['relPath'],
							'targetType' => $targetCfg['targetType'],
							'contentTypeSlug' => $targetCfg['contentTypeSlug'],
						],
						dependsOnKeys: [$contentKey],
					);
				}
			}
		}
	}

	/** @return list<array{absPath: string, relPath: string}> */
	private function locateMarkdownFiles(ImportSource $source): array
	{
		$files = [];
		if (null !== $source->primaryFilePath && is_file($source->primaryFilePath)) {
			$ext = strtolower(pathinfo($source->primaryFilePath, PATHINFO_EXTENSION));
			if (in_array($ext, ['md', 'markdown'], true)) {
				return [['absPath' => $source->primaryFilePath, 'relPath' => basename($source->primaryFilePath)]];
			}
		}

		if (null !== $source->extractedDir && is_dir($source->extractedDir)) {
			$realExtracted = realpath($source->extractedDir);
			$root = rtrim(false !== $realExtracted ? $realExtracted : $source->extractedDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source->extractedDir, \FilesystemIterator::SKIP_DOTS));
			foreach ($it as $file) {
				if (!$file instanceof \SplFileInfo || !$file->isFile()) {
					continue;
				}
				$ext = strtolower($file->getExtension());
				if (!in_array($ext, ['md', 'markdown'], true)) {
					continue;
				}
				$realPath = $file->getRealPath();
				$abs = false !== $realPath ? $realPath : $file->getPathname();
				$rel = str_starts_with($abs, $root) ? substr($abs, strlen($root)) : $file->getFilename();
				$files[] = ['absPath' => $abs, 'relPath' => str_replace('\\', '/', $rel)];
			}
			usort($files, static fn (array $a, array $b): int => strcmp($a['relPath'], $b['relPath']));
		}

		if ([] === $files) {
			throw new \InvalidArgumentException('No Markdown (.md/.markdown) files found in the uploaded source.');
		}

		return $files;
	}

	/** @return list<string> */
	private function extractStringList(mixed $value): array
	{
		if (is_string($value)) {
			return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => '' !== $v));
		}
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $item) {
			if (is_scalar($item)) {
				$s = trim((string) $item);
				if ('' !== $s) {
					$out[] = $s;
				}
			}
		}

		return $out;
	}

	/** @return list<string> */
	private function extractMarkdownImages(string $markdown): array
	{
		if (1 > preg_match_all('/!\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $markdown, $matches)) {
			return [];
		}

		return array_values(array_unique(array_map('trim', $matches[1])));
	}

	private function normalizeRelativePath(string $path): ?string
	{
		$parts = explode('/', str_replace('\\', '/', $path));
		$stack = [];
		foreach ($parts as $part) {
			if ('' === $part || '.' === $part) {
				continue;
			}
			if ('..' === $part) {
				if ([] === $stack) {
					return null;
				}
				array_pop($stack);
				continue;
			}
			$stack[] = $part;
		}

		return [] === $stack ? null : implode('/', $stack);
	}

	private function slugify(string $raw): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', trim($raw)));
		$slug = trim($slug, '-');

		return '' !== $slug ? mb_substr($slug, 0, 120) : 'document';
	}
}
