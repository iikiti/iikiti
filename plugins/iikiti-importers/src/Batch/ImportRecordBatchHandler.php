<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Batch;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchAccessPolicy;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Batch\BatchMessageSkipped;
use iikiti\CMS\Content\SchemaEvolution\SchemaWriteLock;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\TaxonomyRepository;
use iikiti\CMS\Repository\Object\TaxonomyTermRepository;
use iikiti\CMS\Transfer\SiteTransferImporter;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\CustomContent\CustomContentEntryManager;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use iikiti\CMS\Web\Page\PagePathManager;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use iikiti\Extension\Importers\Entity\ImportRun;
use iikiti\Extension\Importers\ImportersBundle;
use iikiti\Extension\Importers\Service\HtmlToBlocksConverter;
use iikiti\Extension\Importers\Service\ImportCredentialVault;
use iikiti\Extension\Importers\Service\ImportMediaIngestor;
use iikiti\Extension\Importers\Service\ImportRedirectGenerator;
use iikiti\Extension\Importers\Service\ImportSourceIdMapper;
use iikiti\Extension\Importers\Service\ImportStagingService;
use iikiti\Extension\Importers\Service\MarkdownToHtmlConverter;

/**
 * Executes a single staged import record (`importers.import_record`) inside the
 * core BatchManager DAG pipeline, reusing SiteTransferImporter, PagePathManager,
 * CustomContentEntryManager, TaxonomyService, ImportMediaIngestor, and
 * optional ImportRedirectGenerator.
 */
final readonly class ImportRecordBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private PluginActivationChecker $activationChecker,
		private SiteRepository $sites,
		private PageRepository $pages,
		private TaxonomyRepository $taxonomies,
		private TaxonomyTermRepository $terms,
		private ContentTypeDefinitionRepository $contentTypes,
		private CustomContentEntryRepository $entries,
		private ImportStagingService $staging,
		private ImportSourceIdMapper $idMapper,
		private ImportCredentialVault $credentials,
		private ImportMediaIngestor $mediaIngestor,
		private MarkdownToHtmlConverter $markdownConverter,
		private HtmlToBlocksConverter $blocksConverter,
		private SiteTransferImporter $siteTransferImporter,
		private PagePathManager $pagePathManager,
		private CustomContentEntryManager $customContentManager,
		private CustomContentEntryValidator $customContentValidator,
		private TaxonomyService $taxonomyService,
		private ImportRedirectGenerator $redirectGenerator,
		private BatchAccessPolicy $accessPolicy,
		private ?SchemaWriteLock $schemaWriteLock = null,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return 'importers.import_record';
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		if ($context->isCancellationRequested()) {
			throw new BatchMessageSkipped('Import run cancellation was requested.');
		}

		$runId = (int) ($message->payload['runId'] ?? 0);
		$siteId = (int) ($message->payload['siteId'] ?? 0);
		$sourceInstanceId = (string) ($message->payload['sourceInstanceId'] ?? '');
		$offset = (int) ($message->payload['offset'] ?? -1);
		$length = (int) ($message->payload['length'] ?? 0);

		if ($runId <= 0 || $siteId <= 0 || '' === $sourceInstanceId) {
			throw new \InvalidArgumentException('Import batch message payload is incomplete.');
		}

		$run = $this->entityManager->find(ImportRun::class, $runId);
		if (!$run instanceof ImportRun || $run->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('Import run not found for target site.');
		}

		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			throw new \InvalidArgumentException('Destination site no longer exists.');
		}

		if (!$this->activationChecker->isActiveForSite(ImportersBundle::PLUGIN_SLUG, $site)) {
			throw new BatchMessageSkipped('iikiti-importers plugin is not active for this site.');
		}

		$stagingDir = $run->getStagingDir();
		if (null === $stagingDir || '' === $stagingDir) {
			throw new \RuntimeException('Import run staging directory is unavailable.');
		}

		$actor = $this->entityManager->find(User::class, $run->getCreatedByUserId());
		if (!$actor instanceof User) {
			throw new \InvalidArgumentException('The importing administrator user no longer exists.');
		}
		if (User::ACCOUNT_STATUS_DEACTIVATED === $actor->getProperties()->get(User::ACCOUNT_STATUS_KEY)?->getValue()) {
			throw new BatchMessageSkipped('The importing administrator account has been deactivated.');
		}
		if (!$this->accessPolicy->canManageSite($actor, $siteId)) {
			throw new BatchMessageSkipped('The importing administrator is no longer authorized to manage this site.');
		}

		$record = $this->staging->readRecordAt($stagingDir, $offset, $length);
		$optionsArr = $run->getOptionsConfig();
		$options = ImportOptions::fromArray($optionsArr);
		$remoteBaseUrl = is_string($optionsArr['remoteBaseUrl'] ?? null) ? $optionsArr['remoteBaseUrl'] : null;

		$callback = function () use ($record, $context, $site, $actor, $siteId, $runId, $sourceInstanceId, $options, $stagingDir, $remoteBaseUrl): void {
			match ($record->kind) {
				NormalizedImportRecord::KIND_TAXONOMY => $this->handleTaxonomy($record, $siteId, $actor, $sourceInstanceId),
				NormalizedImportRecord::KIND_TAXONOMY_TERM => $this->handleTaxonomyTerm($record, $siteId, $actor, $sourceInstanceId),
				NormalizedImportRecord::KIND_MEDIA => $this->handleMedia($record, $site, $actor, $runId, $sourceInstanceId, $options, $stagingDir, $remoteBaseUrl),
				NormalizedImportRecord::KIND_CONTENT => $this->handleContent($record, $context, $site, $actor, $siteId, $sourceInstanceId, $options),
				NormalizedImportRecord::KIND_REDIRECT => $this->handleRedirect($record, $context, $site, $actor, $siteId, $sourceInstanceId),
				default => throw new \InvalidArgumentException(sprintf('Unsupported import record kind "%s".', $record->kind)),
			};
		};
		if (null !== $this->profilerTimer) {
			$this->profilerTimer->measure('iikiti.importers.item.'.$record->kind, $callback, 'importers');
		} else {
			$callback();
		}
	}

	private function handleTaxonomy(NormalizedImportRecord $record, int $siteId, User $actor, string $sourceInstanceId): void
	{
		$slug = (string) ($record->data['slug'] ?? $record->sourceId);
		$label = (string) ($record->data['label'] ?? ucfirst($slug));
		$hierarchical = (bool) ($record->data['hierarchical'] ?? false);
		$objectTypes = is_array($record->data['objectTypes'] ?? null) ? array_values(array_map('strval', $record->data['objectTypes'])) : [];

		$existing = $this->taxonomies->findOneBy(['site' => $siteId, 'slug' => $slug]);
		if (!$existing instanceof Taxonomy) {
			$existing = $this->taxonomyService->createTaxonomy($siteId, $label, $slug, $hierarchical, $objectTypes, $actor);
		}

		$this->storeMap(
			$sourceInstanceId,
			(string) $siteId,
			Taxonomy::class,
			$this->idMapper->numericId(NormalizedImportRecord::KIND_TAXONOMY, $record->sourceId),
			(string) $siteId,
			(int) $existing->getId(),
		);
	}

	private function handleTaxonomyTerm(NormalizedImportRecord $record, int $siteId, User $actor, string $sourceInstanceId): void
	{
		$taxonomySourceId = (string) ($record->data['taxonomySourceId'] ?? '');
		$taxonomySlug = (string) ($record->data['taxonomySlug'] ?? $taxonomySourceId);
		$name = (string) ($record->data['name'] ?? $record->sourceId);
		$slug = (string) ($record->data['slug'] ?? $name);
		$parentSourceId = is_string($record->data['parentSourceId'] ?? null) ? $record->data['parentSourceId'] : null;

		$taxonomy = $this->taxonomies->findOneBy(['site' => $siteId, 'slug' => $taxonomySlug]);
		if (!$taxonomy instanceof Taxonomy) {
			throw new \InvalidArgumentException(sprintf('Target taxonomy "%s" not found for term "%s".', $taxonomySlug, $slug));
		}

		$parentId = null;
		if (null !== $parentSourceId && '' !== $parentSourceId && $taxonomy->isHierarchical()) {
			$mappedParent = $this->findMap(
				$sourceInstanceId,
				(string) $siteId,
				TaxonomyTerm::class,
				$this->idMapper->numericId(NormalizedImportRecord::KIND_TAXONOMY_TERM, $parentSourceId),
				(string) $siteId,
			);
			$parentId = null !== $mappedParent ? (int) $mappedParent : null;
		}

		$existing = $this->terms->findOneBy(['site' => $siteId, 'taxonomyId' => (int) $taxonomy->getId(), 'slug' => $slug]);
		if (!$existing instanceof TaxonomyTerm) {
			$existing = $this->taxonomyService->createTerm($taxonomy, $name, $slug, $parentId, 0, $actor);
		}

		$this->storeMap(
			$sourceInstanceId,
			(string) $siteId,
			TaxonomyTerm::class,
			$this->idMapper->numericId(NormalizedImportRecord::KIND_TAXONOMY_TERM, $record->sourceId),
			(string) $siteId,
			(int) $existing->getId(),
		);
	}

	private function handleMedia(
		NormalizedImportRecord $record,
		Site $site,
		User $actor,
		int $runId,
		string $sourceInstanceId,
		ImportOptions $options,
		string $stagingDir,
		?string $remoteBaseUrl,
	): void {
		$localPath = is_string($record->data['localPath'] ?? null) ? $record->data['localPath'] : null;
		$remoteUrl = is_string($record->data['remoteUrl'] ?? null) ? $record->data['remoteUrl'] : null;
		$title = (string) ($record->data['title'] ?? 'Imported media');
		$originalName = (string) ($record->data['originalName'] ?? 'media');
		$sourceRef = (string) ($record->data['sourceRef'] ?? $record->sourceId);

		if (null !== $localPath && '' !== $localPath && is_file($localPath)) {
			// Defense-in-depth: re-verify local media path is strictly confined inside this run's staging directory.
			$realStaging = realpath($stagingDir);
			$realLocal = realpath($localPath);
			if (false === $realStaging || false === $realLocal || !str_starts_with($realLocal, $realStaging.DIRECTORY_SEPARATOR)) {
				throw new \InvalidArgumentException('Local media path escapes the import run staging directory.');
			}
			$this->mediaIngestor->ingestFromLocalFile($realLocal, $originalName, $title, $site, $actor, $sourceInstanceId, $record->sourceId, $sourceRef);

			return;
		}

		if (null !== $remoteUrl && '' !== $remoteUrl && $options->downloadRemoteMedia) {
			// Only attach vaulted Authorization header when target URL matches the staged remoteBaseUrl origin.
			$authHeader = null;
			if (null !== $remoteBaseUrl && '' !== $remoteBaseUrl) {
				$baseOrigin = UriHelper::extractOrigin($remoteBaseUrl);
				$targetOrigin = UriHelper::extractOrigin($remoteUrl);
				if (null !== $baseOrigin && $baseOrigin === $targetOrigin) {
					$authHeader = $this->credentials->get((int) ($site->getId() ?? 0), $runId);
				}
			}
			$this->mediaIngestor->ingestFromRemoteUrl($remoteUrl, $title, $site, $actor, $sourceInstanceId, $record->sourceId, $authHeader);

			return;
		}

		throw new BatchMessageSkipped(sprintf('No local file or permitted remote URL available for media "%s".', $record->sourceId));
	}

	private function handleContent(
		NormalizedImportRecord $record,
		BatchMessageContext $context,
		Site $site,
		User $actor,
		int $siteId,
		string $sourceInstanceId,
		ImportOptions $options,
	): void {
		$targetType = (string) ($record->data['targetType'] ?? 'page');
		$title = (string) ($record->data['title'] ?? $record->sourceId);
		$slug = (string) ($record->data['slug'] ?? 'item');
		$rawBody = (string) ($record->data['bodyHtml'] ?? '');
		$html = (bool) ($record->data['bodyIsMarkdown'] ?? false) ? $this->markdownConverter->convert($rawBody) : $rawBody;
		$status = (string) ($record->data['status'] ?? 'draft');
		$isPublished = 'published' === $status;

		// Batch-load mapped media IDs in a single query (no N+1).
		$mediaRefs = is_array($record->data['mediaRefs'] ?? null) ? $record->data['mediaRefs'] : [];
		$featuredMediaSourceId = is_string($record->data['featuredMediaSourceId'] ?? null) && '' !== $record->data['featuredMediaSourceId'] ?
			$record->data['featuredMediaSourceId'] :
			null;
		$mediaNumericBySource = [];
		foreach (array_keys($mediaRefs) as $mediaSourceId) {
			$msid = (string) $mediaSourceId;
			if ('' !== $msid) {
				$mediaNumericBySource[$msid] = $this->idMapper->numericId(NormalizedImportRecord::KIND_MEDIA, $msid);
			}
		}
		if (null !== $featuredMediaSourceId && !isset($mediaNumericBySource[$featuredMediaSourceId])) {
			$mediaNumericBySource[$featuredMediaSourceId] = $this->idMapper->numericId(NormalizedImportRecord::KIND_MEDIA, $featuredMediaSourceId);
		}
		$mappedMediaByNum = $this->findMapBatch($sourceInstanceId, (string) $siteId, UploadedDigitalAsset::class, array_values($mediaNumericBySource), (string) $siteId);

		$assetMapByUrl = [];
		$assetUrlByUrl = [];
		foreach ($mediaRefs as $mediaSourceId => $refUrl) {
			if (!is_string($refUrl) || '' === $refUrl) {
				continue;
			}
			$numId = $mediaNumericBySource[(string) $mediaSourceId] ?? null;
			if (null !== $numId && isset($mappedMediaByNum[$numId])) {
				$assetId = (int) $mappedMediaByNum[$numId];
				$assetMapByUrl[$refUrl] = $assetId;
				$assetUrlByUrl[$refUrl] = '/api/public/assets/'.$assetId;
			}
		}

		$blocks = $this->blocksConverter->convert($html, $options->bodyMode, $assetMapByUrl, $assetUrlByUrl);

		// Batch-load mapped taxonomy term IDs in a single query (no N+1).
		$termNumericIds = [];
		foreach (is_array($record->data['termSourceIds'] ?? null) ? $record->data['termSourceIds'] : [] as $termSourceId) {
			if (is_string($termSourceId) && '' !== $termSourceId) {
				$termNumericIds[] = $this->idMapper->numericId(NormalizedImportRecord::KIND_TAXONOMY_TERM, $termSourceId);
			}
		}
		$mappedTermsByNum = $this->findMapBatch($sourceInstanceId, (string) $siteId, TaxonomyTerm::class, $termNumericIds, (string) $siteId);
		$numericTermIds = [];
		$directTermIds = [];
		foreach ($termNumericIds as $numId) {
			if (isset($mappedTermsByNum[$numId])) {
				$numericTermIds[] = $numId;
				$directTermIds[] = (int) $mappedTermsByNum[$numId];
			}
		}

		if ('custom_content' === $targetType) {
			$ctSlug = (string) ($record->data['contentTypeSlug'] ?? '');
			$this->handleCustomContentEntry($record, $siteId, $actor, $sourceInstanceId, $ctSlug, $title, $blocks, $status, $directTermIds, $options);

			return;
		}

		// Target: Page via SiteTransferImporter.
		// Omit parentId, dynamic_blocks, dynamic_blocks_draft, featuredImageAssetId from the transfer payload
		// so SiteTransferImporter::remapKnownReferences() never double-remaps destination IDs as source IDs.
		$pageNumSourceId = $this->idMapper->numericId(NormalizedImportRecord::KIND_CONTENT, $record->sourceId);
		$parentSourceId = is_string($record->data['parentSourceId'] ?? null) ? $record->data['parentSourceId'] : null;
		$parentId = null;
		if (null !== $parentSourceId && '' !== $parentSourceId) {
			$mappedParent = $this->findMap(
				$sourceInstanceId,
				(string) $siteId,
				Page::class,
				$this->idMapper->numericId(NormalizedImportRecord::KIND_CONTENT, $parentSourceId),
				(string) $siteId,
			);
			$parentId = null !== $mappedParent ? (int) $mappedParent : null;
		}

		$featuredAssetId = null;
		if (null !== $featuredMediaSourceId) {
			$thumbNumId = $mediaNumericBySource[$featuredMediaSourceId] ?? null;
			if (null !== $thumbNumId && isset($mappedMediaByNum[$thumbNumId])) {
				$featuredAssetId = (int) $mappedMediaByNum[$thumbNumId];
			}
		}

		$transferPayload = [
			'sourceInstanceId' => $sourceInstanceId,
			'sourceSiteId' => (string) $siteId,
			'destinationSiteId' => (string) $siteId,
			'record' => [
				'type' => Page::class,
				'sourceId' => $pageNumSourceId,
				'createdAt' => is_string($record->data['createdAt'] ?? null) ? $record->data['createdAt'] : null,
				'fields' => [
					'isPublished' => $isPublished,
					'publishState' => $isPublished ? 'published' : 'draft',
				],
				'properties' => [
					'title' => $title,
					'slug' => $slug,
				],
				'taxonomyTermIds' => $numericTermIds,
			],
		];

		$this->siteTransferImporter->importRecord($transferPayload, $context);

		// Re-fetch persisted Page (SiteTransferImporter calls EM::clear()), verify site ownership,
		// apply blocks/parent/featured image directly, and sync hierarchical path safely.
		$mappedPageId = $this->findMap($sourceInstanceId, (string) $siteId, Page::class, $pageNumSourceId, (string) $siteId);
		if (null !== $mappedPageId) {
			$page = $this->pages->find((int) $mappedPageId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($page instanceof Page && (int) $page->getSiteId() === $siteId) {
				if (null !== $parentId) {
					$parentPage = $this->pages->find($parentId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
					if ($parentPage instanceof Page && (int) $parentPage->getSiteId() === $siteId) {
						$page->setParentId($parentId);
					}
				}
				$page->setProperty('dynamic_blocks_draft', $blocks);
				$page->setProperty('dynamic_blocks', $isPublished ? $blocks : ['main' => []]);
				if (null !== $featuredAssetId) {
					$page->setProperty('featuredImageAssetId', $featuredAssetId);
				}
				$this->entityManager->flush();
				$this->pagePathManager->syncPageAndDescendants($page, emitEvents: false);
			}
		}
	}

	/**
	 * @param array<string, list<array<string, mixed>>> $blocks
	 * @param list<int>                                 $termIds
	 */
	private function handleCustomContentEntry(
		NormalizedImportRecord $record,
		int $siteId,
		User $actor,
		string $sourceInstanceId,
		string $ctSlug,
		string $title,
		array $blocks,
		string $status,
		array $termIds,
		ImportOptions $options,
	): void {
		$ct = $this->contentTypes->findOneBy(['site' => $siteId, 'slug' => $ctSlug]);
		if (!$ct instanceof ContentTypeDefinition) {
			throw new \InvalidArgumentException(sprintf('Custom content type "%s" not found for site %d.', $ctSlug, $siteId));
		}

		$numSourceId = $this->idMapper->numericId(NormalizedImportRecord::KIND_CONTENT, $record->sourceId);
		$mappedEntryId = $this->findMap($sourceInstanceId, (string) $siteId, CustomContentEntry::class, $numSourceId, (string) $siteId);

		$rawFields = is_array($record->data['fields'] ?? null) ? $record->data['fields'] : [];
		$fieldMap = is_array($record->data['fieldMap'] ?? null) ? $record->data['fieldMap'] : [];
		$values = [];
		if ([] !== $fieldMap) {
			foreach ($fieldMap as $src => $dst) {
				if (is_string($src) && is_string($dst) && array_key_exists($src, $rawFields)) {
					$values[$dst] = $rawFields[$src];
				}
			}
		} else {
			$values = $rawFields;
		}

		$existingEntry = null !== $mappedEntryId ? $this->entries->find((int) $mappedEntryId, null, null, ['filterBySite' => false, 'filterByPublished' => false]) : null;
		if ($existingEntry instanceof CustomContentEntry && (int) $existingEntry->getSiteId() !== $siteId) {
			throw new BatchMessageSkipped('Mapped custom content entry no longer belongs to the target site.');
		}
		if ($existingEntry instanceof CustomContentEntry) {
			$cleanValues = $this->customContentValidator->validateAndSanitizeEntryValues($ct, $values, $siteId);
			$this->entityManager->getConnection()->transactional(function () use ($existingEntry, $siteId, $ctSlug, $title, $cleanValues, $blocks, $status): void {
				$this->schemaWriteLock?->assertWritable($siteId, $ctSlug);
				if ('' !== trim($title)) {
					$existingEntry->setTitle(mb_substr(trim($title), 0, 255));
				}
				foreach ($cleanValues as $fieldName => $fieldValue) {
					if (null !== $fieldValue) {
						$existingEntry->setProperty($fieldName, $fieldValue);
					}
				}
				$existingEntry->setProperty('dynamic_blocks_draft', $blocks);
				if ('published' === $status) {
					$existingEntry->setIsPublished(true);
					$existingEntry->setPublishState('published');
					$existingEntry->setProperty('dynamic_blocks', $blocks);
				}
				$this->entityManager->flush();
			});
			$entry = $existingEntry;
		} else {
			$upsertMatch = is_string($record->data['upsertMatchProperty'] ?? null) ? $record->data['upsertMatchProperty'] : null;
			$result = $this->customContentManager->createOrUpdate(
				siteId: $siteId,
				contentTypeSlug: $ctSlug,
				title: $title,
				values: $values,
				mode: ImportOptions::CONFLICT_UPSERT === $options->conflictMode && null !== $upsertMatch ? 'upsert' : 'create',
				upsertMatchProperty: $upsertMatch,
				initialStatus: 'published' === $status ? 'published' : 'draft',
				creatorId: (int) ($actor->getId() ?? 0),
			);
			$entry = $result['entry'];
			$entry->setProperty('dynamic_blocks_draft', $blocks);
			if ('published' === $status) {
				$entry->setProperty('dynamic_blocks', $blocks);
			}
			$this->entityManager->flush();
			$this->storeMap($sourceInstanceId, (string) $siteId, CustomContentEntry::class, $numSourceId, (string) $siteId, (int) $entry->getId());
		}

		if ([] !== $termIds) {
			$this->taxonomyService->assignTermsToObject($entry, $termIds);
		}
	}

	private function handleRedirect(
		NormalizedImportRecord $record,
		BatchMessageContext $context,
		Site $site,
		User $actor,
		int $siteId,
		string $sourceInstanceId,
	): void {
		$oldPath = (string) ($record->data['oldPath'] ?? '');
		$contentSourceId = (string) ($record->data['contentSourceId'] ?? '');
		$targetType = (string) ($record->data['targetType'] ?? 'page');

		$entityClass = 'custom_content' === $targetType ? CustomContentEntry::class : Page::class;
		$mappedId = $this->findMap(
			$sourceInstanceId,
			(string) $siteId,
			$entityClass,
			$this->idMapper->numericId(NormalizedImportRecord::KIND_CONTENT, $contentSourceId),
			(string) $siteId,
		);
		if (null === $mappedId) {
			throw new BatchMessageSkipped(sprintf('Target content "%s" was not imported; skipping redirect.', $contentSourceId));
		}

		$newPath = null;
		if (Page::class === $entityClass) {
			$page = $this->pages->find((int) $mappedId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($page instanceof Page && (int) $page->getSiteId() !== $siteId) {
				throw new BatchMessageSkipped('Target page no longer belongs to the target site; skipping redirect.');
			}
			$newPath = $page instanceof Page ? $page->getPagePath() : null;
		} else {
			$entry = $this->entries->find((int) $mappedId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($entry instanceof CustomContentEntry && (int) $entry->getSiteId() !== $siteId) {
				throw new BatchMessageSkipped('Target entry no longer belongs to the target site; skipping redirect.');
			}
			$newPath = $entry instanceof CustomContentEntry ? $entry->getPath() : null;
		}

		if (null === $newPath || '' === trim($newPath)) {
			throw new BatchMessageSkipped('Target content has no public path; skipping redirect.');
		}

		$result = $this->redirectGenerator->createLegacyRedirect(
			$site,
			$oldPath,
			$newPath,
			(int) ($actor->getId() ?? 0),
			sprintf('Auto-created by iikiti-importers for %s', $contentSourceId),
		);

		if ('skipped' === $result['status']) {
			$context->report($result['reason'] ?? 'Redirect skipped.', ['oldPath' => $oldPath, 'newPath' => $newPath]);
		}
	}

	/**
	 * Batch-loads `source_object_id => destination_object_id` mappings in one query.
	 *
	 * @param list<string> $sourceIds
	 *
	 * @return array<string, int|string>
	 */
	private function findMapBatch(
		string $instanceId,
		string $sourceSiteId,
		string $type,
		array $sourceIds,
		string $destinationSiteId,
	): array {
		$unique = array_values(array_unique(array_filter($sourceIds, static fn (string $id): bool => '' !== $id)));
		if ([] === $unique) {
			return [];
		}

		$rows = $this->connection->fetchAllAssociative(
			$this->tableNames->qualifySql(
				'SELECT source_object_id, destination_object_id FROM site_transfer_object_map '.
				'WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND source_object_type = :type '.
				'AND source_object_id IN (:sourceIds) AND destination_site_id = :destinationSite',
			),
			[
				'instance' => $instanceId,
				'sourceSite' => $sourceSiteId,
				'type' => $type,
				'sourceIds' => $unique,
				'destinationSite' => $destinationSiteId,
			],
			['sourceIds' => ArrayParameterType::STRING],
		);

		$map = [];
		foreach ($rows as $row) {
			$src = (string) ($row['source_object_id'] ?? '');
			$dst = $row['destination_object_id'] ?? null;
			if ('' !== $src && (is_int($dst) || is_string($dst))) {
				$map[$src] = $dst;
			}
		}

		return $map;
	}

	private function findMap(
		string $instanceId,
		string $sourceSiteId,
		string $type,
		string $sourceId,
		string $destinationSiteId,
	): int|string|null {
		$id = $this->connection->fetchOne(
			$this->tableNames->qualifySql(
				'SELECT destination_object_id FROM site_transfer_object_map '.
				'WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND source_object_type = :type '.
				'AND source_object_id = :sourceId AND destination_site_id = :destinationSite LIMIT 1',
			),
			[
				'instance' => $instanceId,
				'sourceSite' => $sourceSiteId,
				'type' => $type,
				'sourceId' => $sourceId,
				'destinationSite' => $destinationSiteId,
			],
		);

		return false === $id ? null : $id;
	}

	private function storeMap(
		string $instanceId,
		string $sourceSiteId,
		string $type,
		string $sourceId,
		string $destinationSiteId,
		int $destinationObjectId,
	): void {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		$this->connection->executeStatement(
			$this->tableNames->qualifySql(
				'INSERT INTO site_transfer_object_map (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id, destination_object_id, created_at, updated_at) '.
				'VALUES (:instance, :sourceSite, :type, :sourceId, :destinationSite, :destinationId, :now, :now) '.
				'ON CONFLICT (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id) '.
				'DO UPDATE SET destination_object_id = EXCLUDED.destination_object_id, updated_at = EXCLUDED.updated_at',
			),
			[
				'instance' => $instanceId,
				'sourceSite' => $sourceSiteId,
				'type' => $type,
				'sourceId' => $sourceId,
				'destinationSite' => $destinationSiteId,
				'destinationId' => $destinationObjectId,
				'now' => $now,
			],
		);
	}
}
