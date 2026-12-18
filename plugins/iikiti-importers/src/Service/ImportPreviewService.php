<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use iikiti\Extension\Importers\Driver\ImporterDriverRegistry;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;

/**
 * Dry-run preview pipeline: zero DB mutations. Inspects the full record stream,
 * validates mappings against CustomContentEntryValidator, checks route path
 * collisions, previews converted blocks, and lists planned 301 redirects.
 */
final readonly class ImportPreviewService
{
	public function __construct(
		private ImporterDriverRegistry $drivers,
		private MarkdownToHtmlConverter $markdownConverter,
		private HtmlToBlocksConverter $blocksConverter,
		private ImportRedirectGenerator $redirectGenerator,
		private ContentTypeDefinitionRepository $contentTypes,
		private CustomContentEntryValidator $entryValidator,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function preview(
		string $driverKey,
		ImportSource $source,
		ImportMapping $mapping,
		ImportOptions $options,
		Site $site,
	): array {
		$callback = function () use ($driverKey, $source, $mapping, $options, $site): array {
			$driver = $this->drivers->get($driverKey);
			$siteId = (int) ($site->getId() ?? 0);

			$counts = [
				'total' => 0,
				'taxonomies' => 0,
				'taxonomyTerms' => 0,
				'media' => 0,
				'content' => 0,
				'redirects' => 0,
			];
			$collisions = [];
			$validationErrors = [];
			$warnings = [];
			$samples = [];
			$plannedRedirects = [];
			$contentTypeCache = [];

			$redirectsActive = $this->redirectGenerator->isAvailableForSite($site);
			if ($options->createRedirects && !$redirectsActive) {
				$warnings[] = 'iikiti-redirects plugin is not active for this site; legacy 301 redirects will be skipped during import.';
			}

			foreach ($driver->streamRecords($source, $mapping, $options) as $record) {
				++$counts['total'];
				switch ($record->kind) {
					case NormalizedImportRecord::KIND_TAXONOMY:
						++$counts['taxonomies'];
						break;
					case NormalizedImportRecord::KIND_TAXONOMY_TERM:
						++$counts['taxonomyTerms'];
						break;
					case NormalizedImportRecord::KIND_MEDIA:
						++$counts['media'];
						break;
					case NormalizedImportRecord::KIND_REDIRECT:
						++$counts['redirects'];
						if (count($plannedRedirects) < 25) {
							$plannedRedirects[] = [
								'oldPath' => (string) ($record->data['oldPath'] ?? ''),
								'targetType' => (string) ($record->data['targetType'] ?? 'page'),
								'statusCode' => 301,
							];
						}
						break;
					case NormalizedImportRecord::KIND_CONTENT:
						++$counts['content'];
						$slug = (string) ($record->data['slug'] ?? '');
						$targetType = (string) ($record->data['targetType'] ?? 'page');
						$ctSlug = is_string($record->data['contentTypeSlug'] ?? null) ? $record->data['contentTypeSlug'] : null;

						if ('custom_content' === $targetType && null !== $ctSlug && '' !== $ctSlug) {
							if (!array_key_exists($ctSlug, $contentTypeCache)) {
								$contentTypeCache[$ctSlug] = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => $ctSlug]);
							}
							$ct = $contentTypeCache[$ctSlug];
							if (!$ct instanceof ContentTypeDefinition) {
								$validationErrors[] = ['sourceId' => $record->sourceId, 'message' => sprintf('Custom content type "%s" not found.', $ctSlug)];
							} else {
								$mappedValues = $this->applyFieldMap($record->data);
								try {
									$this->entryValidator->validateAndSanitizeEntryValues($ct, $mappedValues, $siteId);
								} catch (\Throwable $e) {
									$validationErrors[] = ['sourceId' => $record->sourceId, 'message' => $e->getMessage()];
								}
							}
						} elseif ('' !== $slug) {
							$exists = $this->connection->fetchOne(
								$this->tableNames->qualifySql('SELECT 1 FROM page_route_paths WHERE site_id = :siteId AND path = :path LIMIT 1'),
								['siteId' => $siteId, 'path' => $slug],
							);
							if (false !== $exists && count($collisions) < 50) {
								$collisions[] = ['sourceId' => $record->sourceId, 'path' => $slug, 'targetType' => 'page'];
							}
						}

						if (count($samples) < 5) {
							$rawBody = (string) ($record->data['bodyHtml'] ?? '');
							$html = (bool) ($record->data['bodyIsMarkdown'] ?? false) ? $this->markdownConverter->convert($rawBody) : $rawBody;
							$blocks = $this->blocksConverter->convert($html, $options->bodyMode);
							$mainBlocks = $blocks['main'] ?? [];
							$samples[] = [
								'sourceId' => $record->sourceId,
								'title' => (string) ($record->data['title'] ?? ''),
								'slug' => $slug,
								'targetType' => $targetType,
								'contentTypeSlug' => $ctSlug,
								'status' => (string) ($record->data['status'] ?? 'draft'),
								'blockCount' => count($mainBlocks),
								'blockTypes' => array_map(static fn (array $b): string => (string) ($b['type'] ?? 'unknown'), array_slice($mainBlocks, 0, 10)),
								'legacyPath' => $record->data['legacyPath'] ?? null,
							];
						}
						break;
				}
			}

			return [
				'dryRun' => true,
				'counts' => $counts,
				'redirectsPluginActive' => $redirectsActive,
				'collisions' => $collisions,
				'validationErrors' => array_slice($validationErrors, 0, 50),
				'warnings' => $warnings,
				'samples' => $samples,
				'plannedRedirects' => $plannedRedirects,
			];
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.importers.preview', $callback, 'importers') :
			$callback();
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>
	 */
	private function applyFieldMap(array $data): array
	{
		$fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
		$fieldMap = is_array($data['fieldMap'] ?? null) ? $data['fieldMap'] : [];
		if ([] === $fieldMap) {
			return $fields;
		}
		$out = [];
		foreach ($fieldMap as $src => $dst) {
			if (is_string($src) && is_string($dst) && array_key_exists($src, $fields)) {
				$out[$dst] = $fields[$src];
			}
		}

		return $out;
	}
}
