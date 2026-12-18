<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Driver;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Importers\Dto\ImportInspectionResult;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use iikiti\Extension\Importers\Service\ImportSourceIdMapper;
use iikiti\Extension\Importers\Service\ImportUrlValidator;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Drupal importer supporting:
 * - Exported JSON / ZIP bundles (`upload`: JSON:API `{data, included}`, Views Data Export JSON arrays, Single Content Sync JSON).
 * - Live paginated Drupal JSON:API pull (`remote_url`, SSRF-safe via ImportUrlValidator + NoPrivateNetworkHttpClient, max_redirects: 0).
 */
final class DrupalDriver implements ImporterDriverInterface
{
	private const int MAX_JSONAPI_PAGES = 50;
	private const int MAX_JSON_FILE_BYTES = 33_554_432; // 32 MiB
	private const int MAX_JSONAPI_PAGE_BYTES = 16_777_216; // 16 MiB

	private readonly NoPrivateNetworkHttpClient $httpClient;

	public function __construct(
		private readonly ImportSourceIdMapper $idMapper,
		private readonly ImportUrlValidator $urlValidator,
		HttpClientInterface $httpClient,
	) {
		$this->httpClient = new NoPrivateNetworkHttpClient($httpClient);
	}

	#[\Override]
	public function getKey(): string
	{
		return 'drupal';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Drupal (JSON:API & JSON)';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Import Drupal nodes, custom bundles, taxonomy terms, media files, and path aliases via live paginated JSON:API or uploaded JSON/ZIP exports.';
	}

	#[\Override]
	public function getSupportedInputModes(): array
	{
		return ['upload', 'remote_url'];
	}

	#[\Override]
	public function getAcceptedExtensions(): array
	{
		return ['json', 'zip'];
	}

	#[\Override]
	public function getOptionSchema(): array
	{
		return [
			['key' => 'bodyMode', 'label' => 'Body conversion', 'type' => 'select', 'default' => 'blocks', 'options' => [
				['value' => 'blocks', 'label' => 'Structured blocks (headings, images, text)'],
				['value' => 'single_text', 'label' => 'Single text block'],
			]],
			['key' => 'downloadRemoteMedia', 'label' => 'Download remote Drupal file URLs (HTTPS)', 'type' => 'boolean', 'default' => false],
			['key' => 'createRedirects', 'label' => 'Generate 301 redirects for Drupal path aliases', 'type' => 'boolean', 'default' => true],
			['key' => 'defaultStatus', 'label' => 'Import status', 'type' => 'select', 'default' => 'source', 'options' => [
				['value' => 'source', 'label' => 'Preserve Drupal status'],
				['value' => 'draft', 'label' => 'Force draft'],
				['value' => 'published', 'label' => 'Force published'],
			]],
		];
	}

	#[\Override]
	public function inspect(ImportSource $source, ImportOptions $options): ImportInspectionResult
	{
		$bundle = $this->loadDataset($source, $options);
		$typeCounts = [];
		$typeFields = [];
		$taxCounts = [];
		$samples = [];
		$warnings = [];

		foreach ($bundle['terms'] as $term) {
			$vocab = $term['vocabulary'];
			$taxCounts[$vocab] = ($taxCounts[$vocab] ?? 0) + 1;
		}

		foreach ($bundle['items'] as $item) {
			$t = $item['bundle'];
			$typeCounts[$t] = ($typeCounts[$t] ?? 0) + 1;
			$typeFields[$t] ??= ['title' => true, 'slug' => true, 'body' => true, 'status' => true];
			foreach (array_keys($item['fields']) as $f) {
				$typeFields[$t][$f] = true;
			}
			if (count($samples) < 5) {
				$samples[] = [
					'sourceType' => $t,
					'sourceId' => $item['id'],
					'title' => $item['title'],
					'legacyPath' => $item['alias'],
				];
			}
		}

		$sourceTypes = [];
		foreach ($typeCounts as $t => $count) {
			$sourceTypes[] = [
				'sourceType' => $t,
				'label' => ucfirst(str_replace(['_', '-'], ' ', $t)),
				'count' => $count,
				'fields' => array_keys($typeFields[$t] ?? []),
			];
		}

		$taxonomies = [];
		foreach ($taxCounts as $slug => $count) {
			$taxonomies[] = [
				'slug' => $slug,
				'label' => ucfirst(str_replace(['_', '-'], ' ', $slug)),
				'count' => $count,
				'hierarchical' => false,
			];
		}

		return new ImportInspectionResult(
			sourceTypes: $sourceTypes,
			taxonomies: $taxonomies,
			mediaCount: count($bundle['media']),
			samples: $samples,
			warnings: $warnings,
		);
	}

	#[\Override]
	public function streamRecords(ImportSource $source, ImportMapping $mapping, ImportOptions $options): \Generator
	{
		$bundle = $this->loadDataset($source, $options);

		// 1. Taxonomies
		$enabledTaxonomies = [];
		foreach ($bundle['terms'] as $term) {
			$vocab = $term['vocabulary'];
			if (isset($enabledTaxonomies[$vocab])) {
				continue;
			}
			$cfg = $mapping->taxonomyFor($vocab);
			if (!$cfg['enabled']) {
				continue;
			}
			$enabledTaxonomies[$vocab] = $cfg;
			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_TAXONOMY,
				sourceId: $vocab,
				messageKey: $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY, $vocab),
				summary: sprintf('Ensure taxonomy "%s"', $cfg['label']),
				data: [
					'slug' => $cfg['targetSlug'],
					'label' => $cfg['label'],
					'hierarchical' => $cfg['hierarchical'],
					'objectTypes' => $cfg['objectTypes'],
				],
			);
		}

		// 2. Terms
		$termKeyById = [];
		foreach ($bundle['terms'] as $term) {
			$vocab = $term['vocabulary'];
			if (!isset($enabledTaxonomies[$vocab])) {
				continue;
			}
			$termKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY_TERM, $term['id']);
			$termKeyById[$term['id']] = $termKey;
			$taxKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_TAXONOMY, $vocab);

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_TAXONOMY_TERM,
				sourceId: $term['id'],
				messageKey: $termKey,
				summary: sprintf('Ensure term "%s" (%s)', $term['name'], $vocab),
				data: [
					'taxonomySourceId' => $vocab,
					'taxonomySlug' => $enabledTaxonomies[$vocab]['targetSlug'],
					'name' => $term['name'],
					'slug' => $term['slug'],
					'parentSourceId' => null,
				],
				dependsOnKeys: [$taxKey],
			);
		}

		// 3. Media
		$mediaKeyById = [];
		$mediaRefs = [];
		foreach ($bundle['media'] as $media) {
			$localPath = null !== $media['localRel'] ? $source->resolveLocalPath($media['localRel']) : null;
			$remoteUrl = $media['remoteUrl'];
			if (null === $localPath && (null === $remoteUrl || '' === $remoteUrl || !$options->downloadRemoteMedia)) {
				continue;
			}
			$mediaKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_MEDIA, $media['id']);
			$mediaKeyById[$media['id']] = $mediaKey;
			$mediaRefs[$media['id']] = $remoteUrl ?? ($media['localRel'] ?? '');

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_MEDIA,
				sourceId: $media['id'],
				messageKey: $mediaKey,
				summary: sprintf('Import media "%s"', $media['filename']),
				data: [
					'title' => $media['filename'],
					'localPath' => $localPath,
					'originalName' => $media['filename'],
					'remoteUrl' => $options->downloadRemoteMedia ? $remoteUrl : null,
					'sourceRef' => $mediaRefs[$media['id']],
				],
			);
		}

		// 4. Content & redirects
		$emitted = 0;
		foreach ($bundle['items'] as $item) {
			if ($emitted >= $options->maxItems) {
				break;
			}
			$targetCfg = $mapping->targetFor($item['bundle']);
			if (!$targetCfg['enabled']) {
				continue;
			}
			++$emitted;

			$contentKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_CONTENT, $item['id']);
			$deps = [];
			$termSourceIds = [];
			foreach ($item['termIds'] as $tid) {
				if (isset($termKeyById[$tid])) {
					$termSourceIds[] = $tid;
					$deps[] = $termKeyById[$tid];
				}
			}
			$itemMediaRefs = [];
			foreach ($item['mediaIds'] as $mid) {
				if (isset($mediaKeyById[$mid])) {
					$deps[] = $mediaKeyById[$mid];
					$itemMediaRefs[$mid] = $mediaRefs[$mid];
				}
			}

			$status = match ($options->defaultStatus) {
				ImportOptions::STATUS_PUBLISHED => 'published',
				ImportOptions::STATUS_DRAFT => 'draft',
				default => $item['published'] ? 'published' : 'draft',
			};

			yield new NormalizedImportRecord(
				kind: NormalizedImportRecord::KIND_CONTENT,
				sourceId: $item['id'],
				messageKey: $contentKey,
				summary: sprintf('Import %s "%s"', $item['bundle'], '' !== $item['title'] ? $item['title'] : $item['id']),
				data: [
					'sourceType' => $item['bundle'],
					'targetType' => $targetCfg['targetType'],
					'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					'fieldMap' => $targetCfg['fields'],
					'upsertMatchProperty' => $targetCfg['upsertMatchProperty'],
					'title' => $item['title'],
					'slug' => $item['slug'],
					'bodyHtml' => $item['body'],
					'bodyIsMarkdown' => false,
					'status' => $status,
					'createdAt' => $item['createdAt'],
					'parentSourceId' => null,
					'termSourceIds' => array_values(array_unique($termSourceIds)),
					'featuredMediaSourceId' => $item['mediaIds'][0] ?? null,
					'mediaRefs' => $itemMediaRefs,
					'fields' => array_merge(['title' => $item['title'], 'slug' => $item['slug'], 'body' => $item['body']], $item['fields']),
					'legacyPath' => $item['alias'],
				],
				dependsOnKeys: array_values(array_unique($deps)),
			);

			if ($options->createRedirects && null !== $item['alias'] && '' !== $item['alias'] && '/' !== $item['alias']) {
				$redirKey = $this->idMapper->messageKey(NormalizedImportRecord::KIND_REDIRECT, $item['id'].':'.$item['alias']);
				yield new NormalizedImportRecord(
					kind: NormalizedImportRecord::KIND_REDIRECT,
					sourceId: $item['id'].':'.$item['alias'],
					messageKey: $redirKey,
					summary: sprintf('Redirect %s', $item['alias']),
					data: [
						'oldPath' => $item['alias'],
						'contentSourceId' => $item['id'],
						'targetType' => $targetCfg['targetType'],
						'contentTypeSlug' => $targetCfg['contentTypeSlug'],
					],
					dependsOnKeys: [$contentKey],
				);
			}
		}
	}

	/**
	 * @return array{
	 *     items: list<array{id: string, bundle: string, title: string, slug: string, body: string, published: bool, createdAt: ?string, alias: ?string, termIds: list<string>, mediaIds: list<string>, fields: array<string, mixed>}>,
	 *     terms: list<array{id: string, vocabulary: string, name: string, slug: string}>,
	 *     media: list<array{id: string, filename: string, localRel: ?string, remoteUrl: ?string}>
	 * }
	 */
	private function loadDataset(ImportSource $source, ImportOptions $options): array
	{
		if ('remote_url' === $source->inputMode) {
			return $this->fetchFromJsonApi($source, $options);
		}

		$jsonPath = $this->locateJsonFile($source);
		$fileSize = @filesize($jsonPath);
		if (false === $fileSize || $fileSize < 1 || $fileSize > self::MAX_JSON_FILE_BYTES) {
			throw new \InvalidArgumentException(sprintf('Drupal JSON file must be between 1 byte and %d MiB.', self::MAX_JSON_FILE_BYTES / 1_048_576));
		}
		$raw = file_get_contents($jsonPath);
		if (false === $raw) {
			throw new \RuntimeException('Unable to read Drupal JSON export file.');
		}
		$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($decoded)) {
			throw new \InvalidArgumentException('Drupal JSON export must decode to an object or array.');
		}

		return $this->normalizeJsonPayload($decoded, null);
	}

	/**
	 * @return array{
	 *     items: list<array{id: string, bundle: string, title: string, slug: string, body: string, published: bool, createdAt: ?string, alias: ?string, termIds: list<string>, mediaIds: list<string>, fields: array<string, mixed>}>,
	 *     terms: list<array{id: string, vocabulary: string, name: string, slug: string}>,
	 *     media: list<array{id: string, filename: string, localRel: ?string, remoteUrl: ?string}>
	 * }
	 */
	private function fetchFromJsonApi(ImportSource $source, ImportOptions $options): array
	{
		$baseUrl = rtrim($this->urlValidator->assertValid($source->remoteBaseUrl ?? ''), '/');
		$baseOrigin = UriHelper::extractOrigin($baseUrl);
		if (null === $baseOrigin) {
			throw new \InvalidArgumentException('Drupal base URL does not have a valid origin.');
		}
		$endpoint = is_string($source->remoteConfig['endpoint'] ?? null) && '' !== trim($source->remoteConfig['endpoint']) ?
			trim($source->remoteConfig['endpoint']) :
			'/jsonapi/node/article';

		if (str_starts_with($endpoint, 'http')) {
			$nextUrl = $this->urlValidator->assertValid($endpoint);
			if (UriHelper::extractOrigin($nextUrl) !== $baseOrigin) {
				throw new \InvalidArgumentException('Drupal JSON:API endpoint must share the same origin as the base URL.');
			}
		} else {
			$nextUrl = $baseUrl.'/'.ltrim($endpoint, '/');
		}
		$headers = ['Accept' => 'application/vnd.api+json'];
		if (null !== $source->authHeader && '' !== trim($source->authHeader)) {
			$headers['Authorization'] = $source->authHeader;
		}

		$items = [];
		$terms = [];
		$media = [];
		$seenUrls = [];

		for ($page = 0; $page < self::MAX_JSONAPI_PAGES && null !== $nextUrl && count($items) < $options->maxItems; ++$page) {
			$validated = $this->urlValidator->assertValid($nextUrl);
			if (UriHelper::extractOrigin($validated) !== $baseOrigin) {
				throw new \InvalidArgumentException('Drupal JSON:API pagination link crossed origin boundary and was rejected.');
			}
			if (isset($seenUrls[$validated])) {
				break;
			}
			$seenUrls[$validated] = true;

			$response = $this->httpClient->request('GET', $validated, [
				'max_redirects' => 0,
				'timeout' => 20.0,
				'max_duration' => 20.0,
				'headers' => $headers,
			]);
			$status = $response->getStatusCode();
			if (200 !== $status) {
				throw new \RuntimeException(sprintf('Drupal JSON:API request failed with HTTP %d.', $status));
			}

			$bodyBuffer = '';
			$deadline = microtime(true) + 20.0;
			foreach ($this->httpClient->stream($response, 15.0) as $chunk) {
				if ($chunk->isTimeout() || microtime(true) > $deadline) {
					throw new \RuntimeException('Drupal JSON:API response timed out.');
				}
				$content = $chunk->getContent();
				$bodyBuffer .= $content;
				if (strlen($bodyBuffer) > self::MAX_JSONAPI_PAGE_BYTES) {
					throw new \InvalidArgumentException(sprintf('Drupal JSON:API page exceeded the %d MiB limit.', self::MAX_JSONAPI_PAGE_BYTES / 1_048_576));
				}
			}

			$payload = json_decode($bodyBuffer, true, 512, JSON_THROW_ON_ERROR);
			if (!is_array($payload)) {
				throw new \UnexpectedValueException('Drupal JSON:API response must decode to a JSON object.');
			}
			$normalized = $this->normalizeJsonPayload($payload, $baseUrl);
			foreach ($normalized['items'] as $item) {
				$items[] = $item;
			}
			foreach ($normalized['terms'] as $term) {
				$terms[$term['id']] = $term;
			}
			foreach ($normalized['media'] as $m) {
				$media[$m['id']] = $m;
			}

			$nextHref = $payload['links']['next']['href'] ?? ($payload['links']['next'] ?? null);
			$nextUrl = is_string($nextHref) && '' !== $nextHref ? $nextHref : null;
		}

		return [
			'items' => array_slice($items, 0, $options->maxItems),
			'terms' => array_values($terms),
			'media' => array_values($media),
		];
	}

	/**
	 * @param array<mixed> $payload
	 *
	 * @return array{
	 *     items: list<array{id: string, bundle: string, title: string, slug: string, body: string, published: bool, createdAt: ?string, alias: ?string, termIds: list<string>, mediaIds: list<string>, fields: array<string, mixed>}>,
	 *     terms: list<array{id: string, vocabulary: string, name: string, slug: string}>,
	 *     media: list<array{id: string, filename: string, localRel: ?string, remoteUrl: ?string}>
	 * }
	 */
	private function normalizeJsonPayload(array $payload, ?string $baseUrl): array
	{
		$items = [];
		$terms = [];
		$media = [];

		// Case 1: JSON:API envelope `{ data: [...], included: [...] }`
		if (isset($payload['data']) && is_array($payload['data'])) {
			$included = is_array($payload['included'] ?? null) ? $payload['included'] : [];
			foreach ($included as $inc) {
				if (!is_array($inc)) {
					continue;
				}
				$type = (string) ($inc['type'] ?? '');
				$id = (string) ($inc['id'] ?? '');
				$attrs = is_array($inc['attributes'] ?? null) ? $inc['attributes'] : [];
				if ('' === $id) {
					continue;
				}
				if (str_starts_with($type, 'taxonomy_term--')) {
					$sub = substr($type, strlen('taxonomy_term--'));
					$vocab = '' !== $sub ? $sub : 'tags';
					$name = (string) ($attrs['name'] ?? $id);
					$terms[$id] = [
						'id' => $id,
						'vocabulary' => $vocab,
						'name' => $name,
						'slug' => $this->slugify($name),
					];
				} elseif ('file--file' === $type) {
					$uri = is_array($attrs['uri'] ?? null) ? (string) ($attrs['uri']['url'] ?? '') : (string) ($attrs['uri'] ?? '');
					$remoteUrl = '' !== $uri && null !== $baseUrl && str_starts_with($uri, '/') ? $baseUrl.$uri : (str_starts_with($uri, 'https://') || str_starts_with($uri, 'http://') ? $uri : null);
					$baseName = basename($uri);
					$filename = is_string($attrs['filename'] ?? null) && '' !== $attrs['filename'] ? $attrs['filename'] : ('' !== $baseName ? $baseName : 'file');
					$media[$id] = [
						'id' => $id,
						'filename' => $filename,
						'localRel' => '' !== $uri && !str_contains($uri, '://') ? 'files/'.basename($uri) : null,
						'remoteUrl' => $remoteUrl,
					];
				}
			}

			$records = array_is_list($payload['data']) ? $payload['data'] : [$payload['data']];
			foreach ($records as $node) {
				if (!is_array($node)) {
					continue;
				}
				$type = (string) ($node['type'] ?? 'node--article');
				$bundle = str_contains($type, '--') ? explode('--', $type, 2)[1] : $type;
				$id = (string) ($node['id'] ?? '');
				if ('' === $id) {
					continue;
				}
				$attrs = is_array($node['attributes'] ?? null) ? $node['attributes'] : [];
				$rels = is_array($node['relationships'] ?? null) ? $node['relationships'] : [];
				$title = (string) ($attrs['title'] ?? $id);
				$bodyVal = $attrs['body'] ?? '';
				$body = is_array($bodyVal) ? (string) ($bodyVal['processed'] ?? $bodyVal['value'] ?? '') : (string) $bodyVal;
				$pathAlias = is_array($attrs['path'] ?? null) ? ($attrs['path']['alias'] ?? null) : null;
				$alias = is_string($pathAlias) && '' !== trim($pathAlias) ? '/'.ltrim(trim($pathAlias), '/') : null;
				$slug = null !== $alias ? basename($alias) : $this->slugify($title);

				$termIds = [];
				$mediaIds = [];
				foreach ($rels as $rel) {
					$relData = is_array($rel) ? ($rel['data'] ?? null) : null;
					if (!is_array($relData)) {
						continue;
					}
					$relList = array_is_list($relData) ? $relData : [$relData];
					foreach ($relList as $ref) {
						if (!is_array($ref) || !isset($ref['type'], $ref['id'])) {
							continue;
						}
						$refType = (string) $ref['type'];
						$refId = (string) $ref['id'];
						if (str_starts_with($refType, 'taxonomy_term--')) {
							$termIds[] = $refId;
						} elseif ('file--file' === $refType) {
							$mediaIds[] = $refId;
						}
					}
				}

				$customFields = [];
				foreach ($attrs as $k => $v) {
					if (is_string($k) && str_starts_with($k, 'field_') && is_scalar($v)) {
						$customFields[$k] = (string) $v;
					}
				}

				$items[] = [
					'id' => $id,
					'bundle' => $bundle,
					'title' => $title,
					'slug' => $slug,
					'body' => $body,
					'published' => (bool) ($attrs['status'] ?? false),
					'createdAt' => is_string($attrs['created'] ?? null) ? $attrs['created'] : null,
					'alias' => $alias,
					'termIds' => array_values(array_unique($termIds)),
					'mediaIds' => array_values(array_unique($mediaIds)),
					'fields' => $customFields,
				];
			}

			return ['items' => $items, 'terms' => array_values($terms), 'media' => array_values($media)];
		}

		// Case 2: Views Data Export / Single Content Sync flat array or object
		$rows = array_is_list($payload) ? $payload : [$payload];
		foreach ($rows as $idx => $row) {
			if (!is_array($row)) {
				continue;
			}
			$id = (string) ($row['uuid'] ?? $row['nid'] ?? $row['id'] ?? ($idx + 1));
			$bundle = (string) ($row['bundle'] ?? $row['type'] ?? 'article');
			$title = (string) ($row['title'] ?? $id);
			$body = is_array($row['body'] ?? null) ? (string) ($row['body']['value'] ?? '') : (string) ($row['body'] ?? '');
			$aliasRaw = $row['path'] ?? $row['alias'] ?? null;
			$alias = is_string($aliasRaw) && '' !== trim($aliasRaw) ? '/'.ltrim(trim($aliasRaw), '/') : null;

			$items[] = [
				'id' => $id,
				'bundle' => $bundle,
				'title' => $title,
				'slug' => is_string($row['slug'] ?? null) && '' !== trim($row['slug']) ? trim($row['slug']) : $this->slugify($title),
				'body' => $body,
				'published' => (bool) ($row['status'] ?? true),
				'createdAt' => is_string($row['created'] ?? null) ? $row['created'] : null,
				'alias' => $alias,
				'termIds' => [],
				'mediaIds' => [],
				'fields' => array_filter($row, static fn (mixed $v): bool => is_scalar($v)),
			];
		}

		return ['items' => $items, 'terms' => [], 'media' => []];
	}

	private function locateJsonFile(ImportSource $source): string
	{
		if (null !== $source->primaryFilePath && is_file($source->primaryFilePath)) {
			if ('json' === strtolower(pathinfo($source->primaryFilePath, PATHINFO_EXTENSION))) {
				return $source->primaryFilePath;
			}
		}

		if (null !== $source->extractedDir && is_dir($source->extractedDir)) {
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source->extractedDir, \FilesystemIterator::SKIP_DOTS));
			foreach ($it as $file) {
				if ($file instanceof \SplFileInfo && $file->isFile() && 'json' === strtolower($file->getExtension())) {
					return $file->getPathname();
				}
			}
		}

		throw new \InvalidArgumentException('No Drupal JSON file found in the uploaded source.');
	}

	private function slugify(string $raw): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', trim($raw)));
		$slug = trim($slug, '-');

		return '' !== $slug ? mb_substr($slug, 0, 120) : 'item';
	}
}
