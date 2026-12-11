<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Taxonomy;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\LogicalObjectTypeInterface;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Entity\Object\TaxonomyTerm;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\TaxonomyTermRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;

/**
 * Manages {@see Taxonomy} and {@see TaxonomyTerm} lifecycle, uniqueness
 * registries, hierarchy/cycle/depth (`MAX_DEPTH = 8`) invariants, and
 * `object_taxonomy_terms` synchronization.
 */
final readonly class TaxonomyService
{
	public const MAX_DEPTH = 8;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private TaxonomyTermRepository $terms,
		private DatabaseTableNameResolver $tableNames,
		private ?DatabaseCacheManager $cacheManager = null,
		private ?RenderedFragmentCache $renderedFragmentCache = null,
		private ?BulkOperationContext $bulkContext = null,
	) {
	}

	/** @param list<string> $objectTypes */
	public function createTaxonomy(
		int $siteId,
		string $label,
		string $slug,
		bool $hierarchical,
		array $objectTypes,
		User $actor,
	): Taxonomy {
		$cleanLabel = trim($label);
		if ('' === $cleanLabel || mb_strlen($cleanLabel) > 255) {
			throw new \InvalidArgumentException('Taxonomy label must be between 1 and 255 characters.');
		}
		$cleanSlug = $this->validateSlug($slug, 64);

		$taxonomy = new Taxonomy();
		$taxonomy->setProperties(new ArrayCollection());
		$taxonomy->setSiteId($siteId);
		$taxonomy->setCreatorId((int) ($actor->getId() ?? 0));
		$taxonomy->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$taxonomy->setSlug($cleanSlug);
		$taxonomy->setHierarchical($hierarchical);
		$taxonomy->setObjectTypes($objectTypes);
		$taxonomy->setLabel($cleanLabel);

		try {
			$this->entityManager->getConnection()->transactional(function () use ($taxonomy, $siteId, $cleanSlug): void {
				$this->entityManager->persist($taxonomy);
				$this->entityManager->flush();
				$this->entityManager->getConnection()->executeStatement(
					$this->tableNames->qualifySql('INSERT INTO taxonomy_slug_registry (site_id, taxonomy_id, slug) VALUES (:siteId, :taxId, :slug)'),
					['siteId' => $siteId, 'taxId' => (int) $taxonomy->getId(), 'slug' => $cleanSlug],
				);
			});
		} catch (UniqueConstraintViolationException $e) {
			throw new \DomainException(sprintf('Taxonomy slug "%s" already exists in this site.', $cleanSlug), 409, $e);
		}

		return $taxonomy;
	}

	public function createTerm(
		Taxonomy $taxonomy,
		string $name,
		?string $slug,
		?int $parentId,
		int $position,
		User $actor,
	): TaxonomyTerm {
		$cleanName = trim($name);
		if ('' === $cleanName || mb_strlen($cleanName) > 255) {
			throw new \InvalidArgumentException('Term name must be between 1 and 255 characters.');
		}
		$effectiveSlug = null !== $slug && '' !== trim($slug) ? $slug : $cleanName;
		$cleanSlug = $this->validateSlug($effectiveSlug, 128);
		$taxId = (int) $taxonomy->getId();
		$siteId = (int) $taxonomy->getSiteId();

		if (!$taxonomy->isHierarchical() && null !== $parentId) {
			throw new \InvalidArgumentException('Flat (non-hierarchical) taxonomies do not support parent terms.');
		}

		$term = new TaxonomyTerm();
		$term->setProperties(new ArrayCollection());
		$term->setSiteId($siteId);
		$term->setCreatorId((int) ($actor->getId() ?? 0));
		$term->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$term->setTaxonomyId($taxId);
		$term->setParentId($parentId);
		$term->setSlug($cleanSlug);
		$term->setPosition($position);
		$term->setName($cleanName);

		$this->assertValidParent($term, $parentId, $taxId);

		try {
			$this->entityManager->getConnection()->transactional(function () use ($term, $siteId, $taxId, $cleanSlug): void {
				$this->entityManager->persist($term);
				$this->entityManager->flush();
				$this->entityManager->getConnection()->executeStatement(
					$this->tableNames->qualifySql('INSERT INTO taxonomy_term_slug_registry (site_id, taxonomy_id, term_id, slug) VALUES (:siteId, :taxId, :termId, :slug)'),
					['siteId' => $siteId, 'taxId' => $taxId, 'termId' => (int) $term->getId(), 'slug' => $cleanSlug],
				);
				$this->syncTermPaths($term);
			});
		} catch (UniqueConstraintViolationException $e) {
			throw new \DomainException(sprintf('Term slug "%s" already exists in this taxonomy.', $cleanSlug), 409, $e);
		}

		return $term;
	}

	/**
	 * @param array<int, true> $visited
	 */
	public function syncTermPaths(TaxonomyTerm $term, array &$visited = [], bool $flush = true): void
	{
		$termId = (int) ($term->getId() ?? 0);
		if ($termId > 0) {
			if (isset($visited[$termId])) {
				throw new \InvalidArgumentException('Cycle detected in term hierarchy.');
			}
			$visited[$termId] = true;
		}

		$parentPath = '';
		if (null !== $term->getParentId()) {
			$parent = $this->terms->find($term->getParentId(), null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($parent instanceof TaxonomyTerm) {
				$parentPath = trim($parent->getTermPath() ?? $parent->getSlug() ?? '', '/');
			}
		}
		$slug = $term->getSlug() ?? '';
		$path = '' !== $parentPath ? $parentPath.'/'.$slug : $slug;
		if (strlen($path) > 512) {
			throw new \InvalidArgumentException('Taxonomy term path exceeds 512 characters.');
		}
		$term->setTermPath($path);

		if ($termId > 0) {
			foreach ($this->terms->findBy(
				['parentId' => $termId, 'taxonomyId' => $term->getTaxonomyId(), 'site' => $term->getSiteId()],
				['position' => 'ASC', 'id' => 'ASC'],
				null,
				null,
				['filterBySite' => false, 'filterByPublished' => false],
			) as $child) {
				$this->syncTermPaths($child, $visited, false);
			}
		}

		if ($flush) {
			$this->entityManager->flush();
		}
	}

	/**
	 * Atomically replaces assigned term IDs for an object in `object_taxonomy_terms`.
	 *
	 * @param list<int> $termIds
	 */
	public function assignTermsToObject(DbObject $object, array $termIds): void
	{
		$objectId = (int) $object->getId();
		$siteId = (int) $object->getSiteId();
		if ($objectId <= 0) {
			return;
		}

		$logicalType = $object instanceof LogicalObjectTypeInterface ?
			$object->getLogicalObjectType() :
			strtolower((string) ($this->entityManager->getClassMetadata($object::class)->discriminatorValue ?? ''));

		$cleanIds = array_values(array_unique(array_filter(array_map('intval', $termIds), static fn (int $id): bool => $id > 0)));
		$conn = $this->entityManager->getConnection();
		$joinTable = $this->tableNames->resolve('object_taxonomy_terms');
		$objTable = $this->tableNames->resolve('object_lookup');

		$conn->transactional(function () use ($conn, $joinTable, $objTable, $objectId, $siteId, $cleanIds, $logicalType): void {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE object_id = :objId', $joinTable), ['objId' => $objectId]);
			if ([] === $cleanIds) {
				return;
			}
			$rows = $conn->fetchAllAssociative(
				sprintf(
					'SELECT t.id, t.term_taxonomy_id, tax.taxonomy_object_types FROM %s t INNER JOIN %s tax ON tax.id = t.term_taxonomy_id WHERE t.id IN (:ids) AND t.type = \'taxonomyterm\' AND (t.site_id = :siteId OR t.site_id = 0)',
					$objTable,
					$objTable,
				),
				['ids' => $cleanIds, 'siteId' => $siteId],
				['ids' => ArrayParameterType::INTEGER],
			);
			foreach ($rows as $row) {
				$allowedTypesRaw = $row['taxonomy_object_types'] ?? null;
				if (is_string($allowedTypesRaw) && '' !== $allowedTypesRaw) {
					$allowedTypes = json_decode($allowedTypesRaw, true);
					if (is_array($allowedTypes) && [] !== $allowedTypes && '' !== $logicalType && !in_array($logicalType, $allowedTypes, true)) {
						throw new \InvalidArgumentException(sprintf('Taxonomy does not allow object type "%s".', $logicalType));
					}
				}
				$conn->executeStatement(
					sprintf('INSERT INTO %s (object_id, term_id, taxonomy_id, site_id) VALUES (:objId, :termId, :taxId, :siteId) ON CONFLICT DO NOTHING', $joinTable),
					[
						'objId' => $objectId,
						'termId' => (int) $row['id'],
						'taxId' => (int) $row['term_taxonomy_id'],
						'siteId' => $siteId,
					],
				);
			}
		});

		if (null !== $this->bulkContext && $this->bulkContext->isActive()) {
			$this->bulkContext->deferCacheInvalidation([DbObject::class], true, [], false);

			return;
		}

		$this->cacheManager?->bumpGeneration(DbObject::class);
		$this->renderedFragmentCache?->invalidateCmsDependencies();
	}

	/** @return list<int> */
	public function getTermIdsForObject(int $objectId): array
	{
		$rows = $this->entityManager->getConnection()->fetchFirstColumn(
			$this->tableNames->qualifySql('SELECT term_id FROM object_taxonomy_terms WHERE object_id = :objId ORDER BY term_id ASC'),
			['objId' => $objectId],
		);

		return array_map('intval', $rows);
	}

	private function assertValidParent(TaxonomyTerm $term, ?int $parentId, int $taxonomyId): void
	{
		if (null === $parentId) {
			return;
		}
		$termId = $term->getId();
		$depth = 1;
		$cursorId = $parentId;
		$visited = [];
		while (null !== $cursorId) {
			if (null !== $termId && $cursorId === (int) $termId) {
				throw new \InvalidArgumentException('A term cannot be nested under itself or its descendants.');
			}
			if (isset($visited[$cursorId])) {
				throw new \InvalidArgumentException('Cycle detected in term hierarchy.');
			}
			$visited[$cursorId] = true;
			++$depth;
			if ($depth > self::MAX_DEPTH) {
				throw new \InvalidArgumentException(sprintf('Taxonomy term depth cannot exceed %d levels.', self::MAX_DEPTH));
			}
			$parent = $this->terms->find($cursorId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$parent instanceof TaxonomyTerm || $parent->getTaxonomyId() !== $taxonomyId) {
				throw new \InvalidArgumentException('Parent term does not belong to this taxonomy.');
			}
			$cursorId = $parent->getParentId();
		}
	}

	private function validateSlug(string $raw, int $maxLen): string
	{
		$slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', trim($raw)));
		$slug = trim($slug, '-');
		if ('' === $slug || mb_strlen($slug) > $maxLen || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug)) {
			throw new \InvalidArgumentException('Slug must be 1–'.$maxLen.' lowercase alphanumeric/hyphen/underscore characters.');
		}

		return $slug;
	}
}
