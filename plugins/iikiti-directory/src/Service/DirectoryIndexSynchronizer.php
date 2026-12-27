<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;

/**
 * Maintains the denormalized `directory_entry_index` table with flat facet values,
 * sort values, taxonomy term IDs, geo coordinates, and PostgreSQL tsvector search.
 */
final readonly class DirectoryIndexSynchronizer
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private CustomContentEntryRepository $entries,
		private TaxonomyService $taxonomyService,
		private DatabaseCacheManager $cacheManager,
	) {
	}

	public function syncEntry(CustomContentEntry $entry): void
	{
		$entryId = $entry->getId();
		if (null === $entryId) {
			return;
		}
		$siteId = (int) $entry->getSiteId();
		$termIds = $this->taxonomyService->getTermIdsForObject((int) $entryId);

		$facetValues = [];
		$sortValues = [
			'created_date' => $entry->getCreatedDate()?->format(\DateTimeInterface::ATOM) ?? '',
			'title' => $entry->getTitle(),
		];
		$textParts = [$entry->getTitle()];
		$lat = null;
		$lng = null;

		foreach ($entry->getProperties() as $prop) {
			if ($prop->isSecret()) {
				continue;
			}
			$name = $prop->getName();
			$value = $prop->getValue();
			if (is_scalar($value)) {
				$facetValues[$name] = $value;
				$sortValues[$name] = $value;
				$textParts[] = (string) $value;
			} elseif (is_array($value)) {
				$facetValues[$name] = $value;
				if ('geo' === $name && is_numeric($value['latitude'] ?? null) && is_numeric($value['longitude'] ?? null)) {
					$lat = (float) $value['latitude'];
					$lng = (float) $value['longitude'];
				}
			}
		}

		if (null === $lat && is_numeric($facetValues['latitude'] ?? null) && is_numeric($facetValues['longitude'] ?? null)) {
			$lat = (float) $facetValues['latitude'];
			$lng = (float) $facetValues['longitude'];
		}

		if (null !== $lat && ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0)) {
			$lat = null;
			$lng = null;
		}

		$pgTerms = '{'.implode(',', array_map('intval', $termIds)).'}';
		$searchText = mb_substr(trim(implode(' ', $textParts)), 0, 16_384);

		$this->connection->executeStatement(
			sprintf(
				"INSERT INTO %s (
					entry_id, site_id, content_type_slug, title, slug, path,
					is_published, publish_state, latitude, longitude,
					facet_values, sort_values, term_ids, search_vector, updated_at
				) VALUES (
					:entryId, :siteId, :ctSlug, :title, :slug, :path,
					:isPublished, :publishState, :lat, :lng,
					CAST(:facetValues AS jsonb), CAST(:sortValues AS jsonb), CAST(:termIds AS bigint[]),
					to_tsvector('english', :searchText), NOW()
				)
				ON CONFLICT (entry_id) DO UPDATE SET
					site_id = EXCLUDED.site_id,
					content_type_slug = EXCLUDED.content_type_slug,
					title = EXCLUDED.title,
					slug = EXCLUDED.slug,
					path = EXCLUDED.path,
					is_published = EXCLUDED.is_published,
					publish_state = EXCLUDED.publish_state,
					latitude = EXCLUDED.latitude,
					longitude = EXCLUDED.longitude,
					facet_values = EXCLUDED.facet_values,
					sort_values = EXCLUDED.sort_values,
					term_ids = EXCLUDED.term_ids,
					search_vector = EXCLUDED.search_vector,
					updated_at = NOW()",
				$this->tableNames->resolve('directory_entry_index'),
			),
			[
				'entryId' => (int) $entryId,
				'siteId' => $siteId,
				'ctSlug' => $entry->getContentTypeSlug(),
				'title' => mb_substr($entry->getTitle(), 0, 255),
				'slug' => mb_substr($entry->getSlug() ?? '', 0, 128),
				'path' => $entry->getPath(),
				'isPublished' => true === $entry->isPublished() ? 'true' : 'false',
				'publishState' => $entry->getPublishState() ?? 'draft',
				'lat' => $lat,
				'lng' => $lng,
				'facetValues' => json_encode($facetValues, \JSON_THROW_ON_ERROR),
				'sortValues' => json_encode($sortValues, \JSON_THROW_ON_ERROR),
				'termIds' => $pgTerms,
				'searchText' => $searchText,
			],
		);

		$this->cacheManager->bumpGeneration(DirectoryDefinition::class);
	}

	public function removeEntry(int $entryId): void
	{
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE entry_id = :entryId', $this->tableNames->resolve('directory_entry_index')),
			['entryId' => $entryId],
		);
		$this->cacheManager->bumpGeneration(DirectoryDefinition::class);
	}

	public function reindexContentType(int $siteId, string $contentTypeSlug): int
	{
		$qb = $this->entries->createQueryBuilder('e', null, ['filterBySite' => false, 'filterByPublished' => false])
			->leftJoin('e.properties', 'p')
			->addSelect('p')
			->where('e.site = :siteId')
			->andWhere('e.contentTypeSlug = :ctSlug')
			->setParameter('siteId', $siteId)
			->setParameter('ctSlug', strtolower(trim($contentTypeSlug)));

		/** @var list<CustomContentEntry> $rows */
		$rows = $qb->getQuery()->getResult();
		$count = 0;
		foreach ($rows as $entry) {
			$this->syncEntry($entry);
			++$count;
		}
		$this->cacheManager->bumpGeneration(DirectoryDefinition::class);

		return $count;
	}
}
