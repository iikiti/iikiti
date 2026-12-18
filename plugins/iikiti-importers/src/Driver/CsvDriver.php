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
 * Streaming CSV importer (UTF-8 BOM stripping, configurable delimiter,
 * column mapping, multi-value taxonomy columns, and local/remote media support).
 */
final readonly class CsvDriver implements ImporterDriverInterface
{
	public function __construct(
		private ImportSourceIdMapper $idMapper,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'csv';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'CSV (Spreadsheet / Flat File)';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Import Pages or Custom Content Entries from a CSV file or ZIP archive with configurable delimiter, column mapping, taxonomy lists, and media columns.';
	}

	#[\Override]
	public function getSupportedInputModes(): array
	{
		return ['upload'];
	}

	#[\Override]
	public function getAcceptedExtensions(): array
	{
		return ['csv', 'zip'];
	}

	#[\Override]
	public function getOptionSchema(): array
	{
		return [
			['key' => 'csvDelimiter', 'label' => 'Delimiter', 'type' => 'select', 'default' => ',', 'options' => [
				['value' => ',', 'label' => 'Comma (,)'],
				['value' => ';', 'label' => 'Semicolon (;)'],
				['value' => 'tab', 'label' => 'Tab (\\t)'],
			]],
			['key' => 'taxonomyDelimiter', 'label' => 'Taxonomy value separator', 'type' => 'text', 'default' => ','],
			['key' => 'csvBodyIsMarkdown', 'label' => 'Treat body column as Markdown', 'type' => 'boolean', 'default' => false],
			['key' => 'bodyMode', 'label' => 'Body conversion', 'type' => 'select', 'default' => 'blocks', 'options' => [
				['value' => 'blocks', 'label' => 'Structured blocks (headings, images, text)'],
				['value' => 'single_text', 'label' => 'Single text block'],
			]],
			['key' => 'downloadRemoteMedia', 'label' => 'Download remote HTTPS media URLs', 'type' => 'boolean', 'default' => false],
			['key' => 'createRedirects', 'label' => 'Generate 301 redirects for legacy_url column', 'type' => 'boolean', 'default' => true],
		];
	}

	#[\Override]
	public function inspect(ImportSource $source, ImportOptions $options): ImportInspectionResult
	{
		$csvPath = $this->locateCsvFile($source);
		$headers = [];
		$count = 0;
		$samples = [];

		foreach ($this->iterateRows($csvPath, $options->csvDelimiter) as $row) {
			if ([] === $headers) {
				$headers = array_keys($row);
			}
			++$count;
			if (count($samples) < 5) {
				$firstVal = reset($row);
				$fallbackTitle = is_string($firstVal) && '' !== $firstVal ? $firstVal : 'Row '.$count;
				$samples[] = [
					'sourceType' => 'csv',
					'sourceId' => (string) $count,
					'title' => $row['title'] ?? $row['name'] ?? $fallbackTitle,
					'legacyPath' => isset($row['legacy_url']) && '' !== $row['legacy_url'] ? $row['legacy_url'] : null,
				];
			}
		}

		$taxonomies = [];
		foreach (['categories', 'tags'] as $col) {
			if (in_array($col, $headers, true)) {
				$taxonomies[] = [
					'slug' => $col,
					'label' => ucfirst($col),
					'count' => $count,
					'hierarchical' => 'categories' === $col,
				];
			}
		}

		return new ImportInspectionResult(
			sourceTypes: [[
				'sourceType' => 'csv',
				'label' => 'CSV rows',
				'count' => $count,
				'fields' => $headers,
			]],
			taxonomies: $taxonomies,
			mediaCount: in_array('media', $headers, true) || in_array('image', $headers, true) ? $count : 0,
			samples: $samples,
		);
	}

	#[\Override]
	public function streamRecords(ImportSource $source, ImportMapping $mapping, ImportOptions $options): \Generator
	{
		$csvPath = $this->locateCsvFile($source);
		$targetCfg = $mapping->targetFor('csv');
		if (!$targetCfg['enabled']) {
			return;
		}

		$colMap = $mapping->columnMappings;
		$resolveCol = static function (array $row, string $semantic, array $fallbacks) use ($colMap): string {
			$mapped = $colMap[$semantic] ?? null;
			if (is_string($mapped) && '' !== $mapped && isset($row[$mapped])) {
				return trim((string) $row[$mapped]);
			}
			foreach ($fallbacks as $name) {
				if (isset($row[$name])) {
					return trim((string) $row[$name]);
				}
			}

			return '';
		};

		$emittedTaxonomies = [];
		$emittedTerms = [];
		$emittedMedia = [];
		$seenContentIds = [];
		$rowIndex = 0;

		foreach ($this->iterateRows($csvPath, $options->csvDelimiter) as $row) {
			if ($rowIndex >= $options->maxItems) {
				break;
			}
			++$rowIndex;

			$sourceId = $resolveCol($row, 'id', ['id', 'external_id', 'key', 'slug']);
			if ('' === $sourceId) {
				$sourceId = 'row_'.$rowIndex;
			}
			if (isset($seenContentIds[$sourceId])) {
				$sourceId = $sourceId.'_'.$rowIndex;
			}
			$seenContentIds[$sourceId] = true;
			$title = $resolveCol($row, 'title', ['title', 'name', 'heading']);
			$slug = $resolveCol($row, 'slug', ['slug']);
			$body = $resolveCol($row, 'body', ['body', 'content', 'html', 'markdown']);
			$statusRaw = strtolower($resolveCol($row, 'status', ['status', 'state']));
			$legacyUrl = $resolveCol($row, 'legacy_url', ['legacy_url', 'old_url', 'url', 'path']);
			$createdAt = $resolveCol($row, 'published_at', ['published_at', 'date', 'created_at']);
			$mediaCol = $resolveCol($row, 'media', ['media', 'image', 'image_url', 'featured_image']);

			$status = match ($options->defaultStatus) {
				ImportOptions::STATUS_PUBLISHED => 'published',
				ImportOptions::STATUS_DRAFT => 'draft',
				default => in_array($statusRaw, ['publish', 'published', '1', 'true', 'live'], true) ? 'published' : 'draft',
			};

			$deps = [];
			$termSourceIds = [];
			foreach (['categories', 'tags'] as $taxSlug) {
				$rawTerms = $resolveCol($row, $taxSlug, [$taxSlug]);
				if ('' === $rawTerms) {
					continue;
				}
				$taxCfg = $mapping->taxonomyFor($taxSlug);
				if (!$taxCfg['enabled']) {
					continue;
				}
				$taxKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY, $taxSlug);
				if (!isset($emittedTaxonomies[$taxSlug])) {
					$emittedTaxonomies[$taxSlug] = true;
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

				$taxSep = '' !== $options->taxonomyDelimiter ? $options->taxonomyDelimiter : ',';
				foreach (explode($taxSep, $rawTerms) as $part) {
					$label = trim($part);
					if ('' === $label) {
						continue;
					}
					$tSlug = $this->slugify($label);
					$termSourceId = $taxSlug.':'.$tSlug;
					$termKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY_TERM, $termSourceId);
					if (!isset($emittedTerms[$termSourceId])) {
						$emittedTerms[$termSourceId] = true;
						yield new NormalizedImportRecord(
							kind: NormalizedImportRecord::KIND_TAXONOMY_TERM,
							sourceId: $termSourceId,
							messageKey: $termKey,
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
					$termSourceIds[] = $termSourceId;
					$deps[] = $termKey;
				}
			}

			$featuredMediaSourceId = null;
			$mediaRefs = [];
			if ('' !== $mediaCol) {
				$localPath = $source->resolveLocalPath($mediaCol);
				$isRemote = str_starts_with($mediaCol, 'https://') || str_starts_with($mediaCol, 'http://');
				if (null !== $localPath || ($isRemote && $options->downloadRemoteMedia)) {
					$mediaKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_MEDIA, $mediaCol);
					$featuredMediaSourceId = $mediaCol;
					$mediaRefs[$mediaCol] = $mediaCol;
					$deps[] = $mediaKey;
					if (!isset($emittedMedia[$mediaCol])) {
						$emittedMedia[$mediaCol] = true;
						$baseName = pathinfo(basename($mediaCol), PATHINFO_FILENAME);
						$uri = \Uri\Rfc3986\Uri::parse($mediaCol);
						$uriPath = null !== $uri && '' !== $uri->getPath() ? $uri->getPath() : $mediaCol;
						yield new NormalizedImportRecord(
							kind: NormalizedImportRecord::KIND_MEDIA,
							sourceId: $mediaCol,
							messageKey: $mediaKey,
							summary: sprintf('Import media "%s"', basename($mediaCol)),
							data: [
								'title' => '' !== $baseName ? $baseName : 'Media',
								'localPath' => $localPath,
								'originalName' => basename($uriPath),
								'remoteUrl' => $isRemote && $options->downloadRemoteMedia ? $mediaCol : null,
								'sourceRef' => $mediaCol,
							],
						);
					}
				}
			}

			$contentKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_CONTENT, $sourceId);
			$effectiveSlug = '' !== $slug ? $this->slugify($slug) : $this->slugify('' !== $title ? $title : $sourceId);

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_CONTENT,
				sourceId: $sourceId,
				messageKey: $contentKey,
				summary: sprintf('Import CSV row "%s"', '' !== $title ? $title : $sourceId),
				data: [
					'sourceType' => 'csv',
					'targetType' => $targetCfg['targetType'],
					'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					'fieldMap' => $targetCfg['fields'],
					'upsertMatchProperty' => $targetCfg['upsertMatchProperty'],
					'title' => '' !== $title ? $title : $sourceId,
					'slug' => $effectiveSlug,
					'bodyHtml' => $body,
					'bodyIsMarkdown' => $options->csvBodyIsMarkdown,
					'status' => $status,
					'createdAt' => '' !== $createdAt ? $createdAt : null,
					'parentSourceId' => null,
					'termSourceIds' => array_values(array_unique($termSourceIds)),
					'featuredMediaSourceId' => $featuredMediaSourceId,
					'mediaRefs' => $mediaRefs,
					'fields' => $row,
					'legacyPath' => '' !== $legacyUrl ? $legacyUrl : null,
				],
				dependsOnKeys: array_values(array_unique($deps)),
			);

			if ($options->createRedirects && '' !== $legacyUrl && '/' !== $legacyUrl) {
				$redirKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_REDIRECT, $sourceId.':'.$legacyUrl);
				yield new NormalizedImportRecord(
					kind: NormalizedImportRecord::KIND_REDIRECT,
					sourceId: $sourceId.':'.$legacyUrl,
					messageKey: $redirKey,
					summary: sprintf('Redirect %s', $legacyUrl),
					data: [
						'oldPath' => $legacyUrl,
						'contentSourceId' => $sourceId,
						'targetType' => $targetCfg['targetType'],
						'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					],
					dependsOnKeys: [$contentKey],
				);
			}
		}
	}

	/** @return \Generator<int, array<string, string>> */
	private function iterateRows(string $csvPath, string $delimiter): \Generator
	{
		$file = new \SplFileObject($csvPath, 'rb');
		$file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY | \SplFileObject::READ_AHEAD);
		$file->setCsvControl($delimiter, '"', '');

		$headers = null;
		foreach ($file as $row) {
			if (!is_array($row) || (1 === count($row) && null === $row[0])) {
				continue;
			}
			if (null === $headers) {
				$headers = [];
				foreach ($row as $idx => $h) {
					$header = (string) ($h ?? 'col_'.$idx);
					if (0 === $idx && str_starts_with($header, "\xEF\xBB\xBF")) {
						$header = substr($header, 3);
					}
					$clean = strtolower(trim($header));
					$headers[] = '' !== $clean ? $clean : 'col_'.$idx;
				}
				continue;
			}

			$assoc = [];
			foreach ($headers as $idx => $key) {
				$assoc[$key] = isset($row[$idx]) ? (string) $row[$idx] : '';
			}
			yield $assoc;
		}
	}

	private function locateCsvFile(ImportSource $source): string
	{
		if (null !== $source->primaryFilePath && is_file($source->primaryFilePath)) {
			if ('csv' === strtolower(pathinfo($source->primaryFilePath, PATHINFO_EXTENSION))) {
				return $source->primaryFilePath;
			}
		}

		if (null !== $source->extractedDir && is_dir($source->extractedDir)) {
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source->extractedDir, \FilesystemIterator::SKIP_DOTS));
			foreach ($it as $file) {
				if ($file instanceof \SplFileInfo && $file->isFile() && 'csv' === strtolower($file->getExtension())) {
					return $file->getPathname();
				}
			}
		}

		throw new \InvalidArgumentException('No CSV file found in the uploaded source.');
	}

	private function slugify(string $raw): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', trim($raw)));
		$slug = trim($slug, '-');

		return '' !== $slug ? mb_substr($slug, 0, 120) : 'entry';
	}
}
