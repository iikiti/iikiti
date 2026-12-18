<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Driver;

use iikiti\Extension\Importers\Dto\ImportInspectionResult;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use iikiti\Extension\Importers\Service\ImportSourceIdMapper;

/**
 * Streaming WordPress WXR (XML) importer supporting `.xml`, `.wxr`, and `.zip`
 * bundles containing a WXR export plus `wp-content/uploads/...` media files.
 * Uses XMLReader with LIBXML_NONET | LIBXML_COMPACT (no external entity loading).
 */
final readonly class WordPressWxrDriver implements ImporterDriverInterface
{
	public function __construct(
		private ImportSourceIdMapper $idMapper,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'wordpress_wxr';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'WordPress (WXR)';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Import posts, pages, custom post types, categories, tags, media attachments, and legacy URLs from a WordPress WXR XML or ZIP export.';
	}

	#[\Override]
	public function getSupportedInputModes(): array
	{
		return ['upload'];
	}

	#[\Override]
	public function getAcceptedExtensions(): array
	{
		return ['xml', 'wxr', 'zip'];
	}

	#[\Override]
	public function getOptionSchema(): array
	{
		return [
			['key' => 'bodyMode', 'label' => 'Body conversion', 'type' => 'select', 'default' => 'blocks', 'options' => [
				['value' => 'blocks', 'label' => 'Structured blocks (headings, images, text)'],
				['value' => 'single_text', 'label' => 'Single text block'],
			]],
			['key' => 'downloadRemoteMedia', 'label' => 'Download remote attachment URLs (HTTPS)', 'type' => 'boolean', 'default' => false],
			['key' => 'createRedirects', 'label' => 'Generate 301 redirects for legacy permalinks', 'type' => 'boolean', 'default' => true],
			['key' => 'defaultStatus', 'label' => 'Import status', 'type' => 'select', 'default' => 'source', 'options' => [
				['value' => 'source', 'label' => 'Preserve WordPress status'],
				['value' => 'draft', 'label' => 'Force draft'],
				['value' => 'published', 'label' => 'Force published'],
			]],
		];
	}

	#[\Override]
	public function inspect(ImportSource $source, ImportOptions $options): ImportInspectionResult
	{
		$xmlPath = $this->locateWxrFile($source);
		$typeCounts = [];
		$typeFields = [];
		$taxCounts = [];
		$mediaCount = 0;
		$samples = [];
		$warnings = [];

		$reader = $this->openReader($xmlPath);
		try {
			while ($reader->read()) {
				if (\XMLReader::ELEMENT !== $reader->nodeType) {
					continue;
				}
				$name = $reader->name;

				if ('wp:category' === $name) {
					$taxCounts['category'] = ($taxCounts['category'] ?? 0) + 1;
					continue;
				}
				if ('wp:tag' === $name) {
					$taxCounts['post_tag'] = ($taxCounts['post_tag'] ?? 0) + 1;
					continue;
				}
				if ('wp:term' === $name) {
					$xml = $this->readNodeXml($reader);
					if (null !== $xml) {
						$tax = $this->xmlText($xml, 'term_taxonomy', 'http://wordpress.org/export/1.2/') ?? 'term';
						$taxCounts[$tax] = ($taxCounts[$tax] ?? 0) + 1;
					}
					continue;
				}
				if ('item' === $name) {
					$item = $this->parseItem($this->readNodeXml($reader));
					if (null === $item) {
						continue;
					}
					if ('attachment' === $item['postType']) {
						++$mediaCount;
						continue;
					}
					$pt = $item['postType'];
					$typeCounts[$pt] = ($typeCounts[$pt] ?? 0) + 1;
					$typeFields[$pt] ??= ['title' => true, 'slug' => true, 'body' => true, 'excerpt' => true, 'status' => true, 'publishedAt' => true];
					foreach (array_keys($item['meta']) as $metaKey) {
						$typeFields[$pt][$metaKey] = true;
					}
					if (count($samples) < 5) {
						$samples[] = [
							'sourceType' => $pt,
							'sourceId' => $item['id'],
							'title' => $item['title'],
							'slug' => $item['slug'],
							'legacyPath' => $this->extractPath($item['link']),
						];
					}
				}
			}
		} finally {
			$reader->close();
		}

		$sourceTypes = [];
		foreach ($typeCounts as $pt => $count) {
			$sourceTypes[] = [
				'sourceType' => $pt,
				'label' => ucfirst(str_replace(['_', '-'], ' ', $pt)),
				'count' => $count,
				'fields' => array_keys($typeFields[$pt] ?? []),
			];
		}

		$taxonomies = [];
		foreach ($taxCounts as $slug => $count) {
			$taxonomies[] = [
				'slug' => $slug,
				'label' => 'post_tag' === $slug ? 'Tags' : ucfirst(str_replace(['_', '-'], ' ', $slug)),
				'count' => $count,
				'hierarchical' => 'category' === $slug,
			];
		}

		if ($mediaCount > 0 && null === $source->extractedDir && !$options->downloadRemoteMedia) {
			$warnings[] = sprintf('Found %d attachment(s). Upload a ZIP bundle with wp-content/uploads/ or enable remote HTTPS media downloads to ingest them into DAM.', $mediaCount);
		}

		return new ImportInspectionResult(
			sourceTypes: $sourceTypes,
			taxonomies: $taxonomies,
			mediaCount: $mediaCount,
			samples: $samples,
			warnings: $warnings,
		);
	}

	#[\Override]
	public function streamRecords(ImportSource $source, ImportMapping $mapping, ImportOptions $options): \Generator
	{
		$xmlPath = $this->locateWxrFile($source);
		$taxonomiesEmitted = [];
		$termKeyByTaxAndSlug = [];
		$mediaKeyBySourceId = [];
		$mediaRefs = [];
		$pendingTerms = [];
		$pendingContent = [];
		$contentCount = 0;

		$reader = $this->openReader($xmlPath);
		try {
			while ($reader->read()) {
				if (\XMLReader::ELEMENT !== $reader->nodeType) {
					continue;
				}
				$name = $reader->name;

				if ('wp:category' === $name) {
					$node = $this->readNodeXml($reader);
					$parsed = $this->parseWpTaxonomyTerm($node, 'category', 'category_nicename', 'cat_name', 'category_parent');
					if (null !== $parsed) {
						$pendingTerms[] = $parsed;
					}
					continue;
				}
				if ('wp:tag' === $name) {
					$node = $this->readNodeXml($reader);
					$parsed = $this->parseWpTaxonomyTerm($node, 'post_tag', 'tag_slug', 'tag_name', null);
					if (null !== $parsed) {
						$pendingTerms[] = $parsed;
					}
					continue;
				}
				if ('wp:term' === $name) {
					$node = $this->readNodeXml($reader);
					$parsed = $this->parseWpGenericTerm($node);
					if (null !== $parsed) {
						$pendingTerms[] = $parsed;
					}
					continue;
				}

				if ('item' !== $name) {
					continue;
				}

				$item = $this->parseItem($this->readNodeXml($reader));
				if (null === $item) {
					continue;
				}

				if ('attachment' === $item['postType']) {
					$attachmentUrl = $item['attachmentUrl'];
					$localRel = $this->guessLocalUploadPath($attachmentUrl);
					$localPath = null !== $localRel ? $source->resolveLocalPath($localRel) : null;
					if (null === $localPath && '' === $attachmentUrl) {
						continue;
					}
					if (null === $localPath && !$options->downloadRemoteMedia) {
						continue;
					}
					$mediaKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_MEDIA, $item['id']);
					$mediaKeyBySourceId[$item['id']] = $mediaKey;
					$mediaRefs[$item['id']] = $attachmentUrl;

					$attUri = \Uri\Rfc3986\Uri::parse($attachmentUrl);
					$attPath = null !== $attUri && '' !== $attUri->getPath() ? $attUri->getPath() : ('' !== $item['slug'] ? $item['slug'] : 'media');
					yield new NormalizedImportRecord(
						kind: NormalizedImportRecord::KIND_MEDIA,
						sourceId: $item['id'],
						messageKey: $mediaKey,
						summary: sprintf('Import media "%s"', '' !== $item['title'] ? $item['title'] : $item['id']),
						data: [
							'title' => $item['title'],
							'localPath' => $localPath,
							'originalName' => basename($attPath),
							'remoteUrl' => $options->downloadRemoteMedia ? $attachmentUrl : null,
							'sourceRef' => $attachmentUrl,
						],
					);
					continue;
				}

				$targetCfg = $mapping->targetFor($item['postType']);
				if (!$targetCfg['enabled']) {
					continue;
				}
				if ($contentCount >= $options->maxItems) {
					continue;
				}
				++$contentCount;
				$pendingContent[] = $item;
			}
		} finally {
			$reader->close();
		}

		// 1. Emit taxonomies
		$enabledTaxonomies = [];
		foreach ($pendingTerms as $term) {
			$taxSlug = $term['taxonomy'];
			if (isset($taxonomiesEmitted[$taxSlug])) {
				continue;
			}
			$taxCfg = $mapping->taxonomyFor($taxSlug);
			if (!$taxCfg['enabled']) {
				continue;
			}
			$taxonomiesEmitted[$taxSlug] = true;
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
		}

		// 2. Emit taxonomy terms (parents before children when possible)
		$termSlugToKey = [];
		foreach ($pendingTerms as $term) {
			$taxSlug = $term['taxonomy'];
			if (!isset($enabledTaxonomies[$taxSlug])) {
				continue;
			}
			$taxKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY, $taxSlug);
			$termSourceId = $taxSlug.':'.$term['slug'];
			$termKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY_TERM, $termSourceId);
			$termSlugToKey[$termSourceId] = $termKey;
			$termKeyByTaxAndSlug[$taxSlug][$term['slug']] = $termSourceId;
		}

		$emittedTerms = [];
		foreach ($pendingTerms as $term) {
			$taxSlug = $term['taxonomy'];
			if (!isset($enabledTaxonomies[$taxSlug])) {
				continue;
			}
			$termSourceId = $taxSlug.':'.$term['slug'];
			if (isset($emittedTerms[$termSourceId])) {
				continue;
			}
			$emittedTerms[$termSourceId] = true;
			$taxKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY, $taxSlug);
			$deps = [$taxKey];
			$parentTermSourceId = null;
			if (null !== $term['parentSlug'] && '' !== $term['parentSlug'] && $term['parentSlug'] !== $term['slug']) {
				$candidateParent = $taxSlug.':'.$term['parentSlug'];
				if (isset($termSlugToKey[$candidateParent])) {
					$parentTermSourceId = $candidateParent;
					$deps[] = $termSlugToKey[$candidateParent];
				}
			}

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_TAXONOMY_TERM,
				sourceId: $termSourceId,
				messageKey: $termSlugToKey[$termSourceId],
				summary: sprintf('Ensure term "%s" (%s)', $term['name'], $taxSlug),
				data: [
					'taxonomySourceId' => $taxSlug,
					'taxonomySlug' => $enabledTaxonomies[$taxSlug]['targetSlug'],
					'name' => $term['name'],
					'slug' => $term['slug'],
					'parentSourceId' => $parentTermSourceId,
				],
				dependsOnKeys: $deps,
			);
		}

		// 3. Emit content items & legacy redirects (guard parent cycles)
		$contentKeyById = [];
		$parentById = [];
		foreach ($pendingContent as $item) {
			$contentKeyById[$item['id']] = $this->idMapper->messageKey(NormalizedImportRecord::KIND_CONTENT, $item['id']);
			$parentById[$item['id']] = $item['parentId'];
		}

		foreach ($pendingContent as $item) {
			$targetCfg = $mapping->targetFor($item['postType']);
			$contentKey = $contentKeyById[$item['id']];
			$deps = [];

			$parentSourceId = null;
			if ($targetCfg['preserveHierarchy'] && null !== $item['parentId'] && isset($contentKeyById[$item['parentId']])) {
				if (!$this->createsCycle($item['id'], $item['parentId'], $parentById)) {
					$parentSourceId = $item['parentId'];
					$deps[] = $contentKeyById[$parentSourceId];
				}
			}

			$termSourceIds = [];
			foreach ($item['terms'] as $t) {
				$taxSlug = $t['taxonomy'];
				if (!isset($enabledTaxonomies[$taxSlug])) {
					continue;
				}
				$tid = $termKeyByTaxAndSlug[$taxSlug][$t['slug']] ?? null;
				if (null !== $tid && isset($termSlugToKey[$tid])) {
					$termSourceIds[] = $tid;
					$deps[] = $termSlugToKey[$tid];
				}
			}

			$itemMediaRefs = [];
			$thumbId = $item['meta']['_thumbnail_id'] ?? null;
			if (is_string($thumbId) && isset($mediaKeyBySourceId[$thumbId])) {
				$deps[] = $mediaKeyBySourceId[$thumbId];
				if (isset($mediaRefs[$thumbId])) {
					$itemMediaRefs[$thumbId] = $mediaRefs[$thumbId];
				}
			}
			// Include inline <img> references so content depends on its embedded media too.
			foreach ($mediaRefs as $mid => $refUrl) {
				if ('' !== $refUrl && str_contains($item['content'], $refUrl)) {
					$itemMediaRefs[$mid] = $refUrl;
					if (isset($mediaKeyBySourceId[$mid])) {
						$deps[] = $mediaKeyBySourceId[$mid];
					}
				}
			}

			$status = match ($options->defaultStatus) {
				ImportOptions::STATUS_PUBLISHED => 'published',
				ImportOptions::STATUS_DRAFT => 'draft',
				default => 'publish' === $item['status'] ? 'published' : 'draft',
			};

			$fields = [
				'title' => $item['title'],
				'slug' => $item['slug'],
				'excerpt' => $item['excerpt'],
				'body' => $item['content'],
			];
			foreach ($item['meta'] as $metaKey => $metaVal) {
				if (!str_starts_with($metaKey, '_')) {
					$fields[$metaKey] = $metaVal;
				}
			}

			$legacyPath = $this->extractPath($item['link']);

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_CONTENT,
				sourceId: $item['id'],
				messageKey: $contentKey,
				summary: sprintf('Import %s "%s"', $item['postType'], '' !== $item['title'] ? $item['title'] : $item['id']),
				data: [
					'sourceType' => $item['postType'],
					'targetType' => $targetCfg['targetType'],
					'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					'fieldMap' => $targetCfg['fields'],
					'upsertMatchProperty' => $targetCfg['upsertMatchProperty'],
					'title' => $item['title'],
					'slug' => $item['slug'],
					'bodyHtml' => $item['content'],
					'bodyIsMarkdown' => false,
					'status' => $status,
					'createdAt' => $item['dateGmt'],
					'parentSourceId' => $parentSourceId,
					'termSourceIds' => array_values(array_unique($termSourceIds)),
					'featuredMediaSourceId' => is_string($thumbId) && isset($mediaKeyBySourceId[$thumbId]) ? $thumbId : null,
					'mediaRefs' => $itemMediaRefs,
					'fields' => $fields,
					'legacyPath' => $legacyPath,
				],
				dependsOnKeys: array_values(array_unique($deps)),
			);

			if ($options->createRedirects && null !== $legacyPath && '' !== $legacyPath && '/' !== $legacyPath) {
				$redirKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_REDIRECT, $item['id'].':'.$legacyPath);
				yield new NormalizedImportRecord(
					kind: NormalizedImportRecord::KIND_REDIRECT,
					sourceId: $item['id'].':'.$legacyPath,
					messageKey: $redirKey,
					summary: sprintf('Redirect %s', $legacyPath),
					data: [
						'oldPath' => $legacyPath,
						'contentSourceId' => $item['id'],
						'targetType' => $targetCfg['targetType'],
						'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					],
					dependsOnKeys: [$contentKey],
				);
			}
		}
	}

	private function locateWxrFile(ImportSource $source): string
	{
		if (null !== $source->primaryFilePath && is_file($source->primaryFilePath)) {
			$ext = strtolower(pathinfo($source->primaryFilePath, PATHINFO_EXTENSION));
			if (in_array($ext, ['xml', 'wxr'], true)) {
				return $source->primaryFilePath;
			}
		}

		if (null !== $source->extractedDir && is_dir($source->extractedDir)) {
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source->extractedDir, \FilesystemIterator::SKIP_DOTS));
			foreach ($it as $file) {
				if (!$file instanceof \SplFileInfo || !$file->isFile()) {
					continue;
				}
				$ext = strtolower($file->getExtension());
				if (in_array($ext, ['xml', 'wxr'], true)) {
					return $file->getPathname();
				}
			}
		}

		throw new \InvalidArgumentException('No WordPress WXR (.xml/.wxr) file found in the uploaded source.');
	}

	private function openReader(string $xmlPath): \XMLReader
	{
		$reader = \XMLReader::open($xmlPath, null, LIBXML_NONET | LIBXML_COMPACT);
		if (!$reader instanceof \XMLReader) {
			throw new \InvalidArgumentException('Unable to open WordPress WXR XML file.');
		}

		return $reader;
	}

	private function readNodeXml(\XMLReader $reader): ?\SimpleXMLElement
	{
		$outer = $reader->readOuterXml();
		if ('' === $outer) {
			return null;
		}
		$prev = libxml_use_internal_errors(true);
		try {
			$xml = simplexml_load_string($outer, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);

			return $xml instanceof \SimpleXMLElement ? $xml : null;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
		}
	}

	/**
	 * @return array{
	 *     id: string,
	 *     postType: string,
	 *     title: string,
	 *     slug: string,
	 *     link: string,
	 *     content: string,
	 *     excerpt: string,
	 *     status: string,
	 *     dateGmt: ?string,
	 *     parentId: ?string,
	 *     attachmentUrl: string,
	 *     terms: list<array{taxonomy: string, slug: string, name: string}>,
	 *     meta: array<string, string>
	 * }|null
	 */
	private function parseItem(?\SimpleXMLElement $item): ?array
	{
		if (!$item instanceof \SimpleXMLElement) {
			return null;
		}
		$wp = $item->children('http://wordpress.org/export/1.2/');
		$contentNs = $item->children('http://purl.org/rss/1.0/modules/content/');
		$excerptNs = $item->children('http://wordpress.org/export/1.2/excerpt/');

		$id = trim((string) ($wp->post_id ?? ''));
		if ('' === $id) {
			return null;
		}
		$postType = trim((string) ($wp->post_type ?? 'post'));
		$parentRaw = trim((string) ($wp->post_parent ?? ''));
		$parentId = '' !== $parentRaw && '0' !== $parentRaw ? $parentRaw : null;
		$dateGmtRaw = trim((string) ($wp->post_date_gmt ?? ''));
		$dateGmt = ('' !== $dateGmtRaw && '0000-00-00 00:00:00' !== $dateGmtRaw) ? $dateGmtRaw : null;

		$terms = [];
		foreach ($item->category as $cat) {
			$attrs = $cat->attributes();
			$domain = trim((string) ($attrs['domain'] ?? 'category'));
			$nicename = trim((string) ($attrs['nicename'] ?? ''));
			$label = trim((string) $cat);
			if ('' !== $nicename) {
				$terms[] = ['taxonomy' => $domain, 'slug' => $nicename, 'name' => '' !== $label ? $label : $nicename];
			}
		}

		$meta = [];
		foreach ($wp->postmeta as $pm) {
			$k = trim((string) ($pm->meta_key ?? ''));
			$v = (string) ($pm->meta_value ?? '');
			if ('' !== $k) {
				$meta[$k] = $v;
			}
		}

		$rawTitle = trim((string) ($item->title ?? ''));
		$rawSlug = trim((string) ($wp->post_name ?? ''));
		if ('' === $rawSlug) {
			$slugBase = '' !== $rawTitle ? $rawTitle : 'item-'.$id;
			$cleaned = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', $slugBase));
			$cleaned = trim($cleaned, '-');
			$rawSlug = '' !== $cleaned ? mb_substr($cleaned, 0, 120) : 'item-'.$id;
		}

		return [
			'id' => $id,
			'postType' => '' !== $postType ? $postType : 'post',
			'title' => $rawTitle,
			'slug' => $rawSlug,
			'link' => trim((string) ($item->link ?? '')),
			'content' => (string) ($contentNs->encoded ?? ''),
			'excerpt' => (string) ($excerptNs->encoded ?? ''),
			'status' => strtolower(trim((string) ($wp->status ?? 'draft'))),
			'dateGmt' => $dateGmt,
			'parentId' => $parentId,
			'attachmentUrl' => trim((string) ($wp->attachment_url ?? '')),
			'terms' => $terms,
			'meta' => $meta,
		];
	}

	/** @return array{taxonomy: string, slug: string, name: string, parentSlug: ?string}|null */
	private function parseWpTaxonomyTerm(?\SimpleXMLElement $xml, string $taxonomy, string $slugField, string $nameField, ?string $parentField): ?array
	{
		if (!$xml instanceof \SimpleXMLElement) {
			return null;
		}
		$wp = $xml->children('http://wordpress.org/export/1.2/');
		$slug = trim((string) ($wp->{$slugField} ?? ''));
		$name = trim((string) ($wp->{$nameField} ?? ''));
		if ('' === $slug) {
			return null;
		}
		$parent = null !== $parentField ? trim((string) ($wp->{$parentField} ?? '')) : '';

		return [
			'taxonomy' => $taxonomy,
			'slug' => $slug,
			'name' => '' !== $name ? $name : $slug,
			'parentSlug' => '' !== $parent ? $parent : null,
		];
	}

	/** @return array{taxonomy: string, slug: string, name: string, parentSlug: ?string}|null */
	private function parseWpGenericTerm(?\SimpleXMLElement $xml): ?array
	{
		if (!$xml instanceof \SimpleXMLElement) {
			return null;
		}
		$wp = $xml->children('http://wordpress.org/export/1.2/');
		$tax = trim((string) ($wp->term_taxonomy ?? ''));
		$slug = trim((string) ($wp->term_slug ?? ''));
		$name = trim((string) ($wp->term_name ?? ''));
		if ('' === $tax || '' === $slug) {
			return null;
		}
		$parent = trim((string) ($wp->term_parent ?? ''));

		return [
			'taxonomy' => $tax,
			'slug' => $slug,
			'name' => '' !== $name ? $name : $slug,
			'parentSlug' => '' !== $parent ? $parent : null,
		];
	}

	private function xmlText(\SimpleXMLElement $xml, string $child, string $ns): ?string
	{
		$nodes = $xml->children($ns);
		$val = trim((string) ($nodes->{$child} ?? ''));

		return '' !== $val ? $val : null;
	}

	private function guessLocalUploadPath(string $url): ?string
	{
		if ('' === $url) {
			return null;
		}
		$uri = \Uri\Rfc3986\Uri::parse($url);
		$path = null !== $uri ? $uri->getPath() : '';
		if ('' === $path) {
			return null;
		}
		if (false !== ($pos = strpos($path, 'wp-content/uploads/'))) {
			return substr($path, $pos);
		}

		return ltrim($path, '/');
	}

	private function extractPath(string $link): ?string
	{
		if ('' === $link) {
			return null;
		}
		$uri = \Uri\Rfc3986\Uri::parse($link);
		$path = null !== $uri ? $uri->getPath() : '';
		if ('' === $path) {
			return null;
		}
		$normalized = '/'.ltrim($path, '/');

		return strlen($normalized) > 1 ? rtrim($normalized, '/') : $normalized;
	}

	/** @param array<string, ?string> $parentById */
	private function createsCycle(string $id, string $candidateParent, array $parentById): bool
	{
		$visited = [$id => true];
		$cursor = $candidateParent;
		while (null !== $cursor) {
			if (isset($visited[$cursor])) {
				return true;
			}
			$visited[$cursor] = true;
			$cursor = $parentById[$cursor] ?? null;
		}

		return false;
	}
}
