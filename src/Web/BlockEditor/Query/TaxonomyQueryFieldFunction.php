<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves `fn:taxonomy:<slug>` query bindings to a comma-separated list of
 * assigned term names for the rendered object.
 */
#[AutoconfigureTag('iikiti.cms.query_field')]
final class TaxonomyQueryFieldFunction implements QueryFieldFunctionInterface, ResetInterface
{
	/** @var array<string, string> */
	private array $cache = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->cache = [];
	}

	/**
	 * Batch-prefetch term labels for a list of object IDs and a taxonomy slug.
	 *
	 * @param list<int> $objectIds
	 */
	public function prefetch(array $objectIds, string $taxonomySlug, ?int $siteId = null): void
	{
		$cleanIds = array_values(array_unique(array_filter(array_map('intval', $objectIds), static fn (int $id): bool => $id > 0)));
		$slug = trim($taxonomySlug);
		if ([] === $cleanIds || '' === $slug) {
			return;
		}
		$siteScope = $siteId ?? -1;
		$missing = [];
		foreach ($cleanIds as $id) {
			if (!isset($this->cache[$id.':'.$slug.':'.$siteScope])) {
				$missing[] = $id;
			}
		}
		if ([] === $missing) {
			return;
		}

		$conn = $this->entityManager->getConnection();
		$rows = $conn->fetchAllAssociative(
			sprintf(
				'SELECT ott.object_id, COALESCE(p.value #>> \'{}\', t.term_slug) AS label '.
				'FROM %s ott '.
				'INNER JOIN %s t ON t.id = ott.term_id '.
				'INNER JOIN %s tax ON tax.id = ott.taxonomy_id '.
				'LEFT JOIN %s p ON p.object_id = t.id AND p.name = \'name\' '.
				'WHERE ott.object_id IN (:ids) AND tax.taxonomy_slug = :taxSlug'.
				(null !== $siteId ? ' AND (tax.site_id = :siteId OR tax.site_id = 0)' : '').
				' ORDER BY ott.object_id ASC, t.term_position ASC, t.id ASC',
				$this->tableNames->resolve('object_taxonomy_terms'),
				$this->tableNames->resolve('object_lookup'),
				$this->tableNames->resolve('object_lookup'),
				$this->tableNames->resolve('object_properties'),
			),
			null !== $siteId ? ['ids' => $missing, 'taxSlug' => $slug, 'siteId' => $siteId] : ['ids' => $missing, 'taxSlug' => $slug],
			['ids' => ArrayParameterType::INTEGER],
		);

		$grouped = [];
		foreach ($rows as $row) {
			$grouped[(int) $row['object_id']][] = (string) $row['label'];
		}
		foreach ($missing as $id) {
			$this->cache[$id.':'.$slug.':'.$siteScope] = isset($grouped[$id]) ? implode(', ', $grouped[$id]) : '';
		}
	}

	#[\Override]
	public function fields(?string $objectType): array
	{
		return [
			['key' => 'taxonomy', 'label' => 'Taxonomy terms', 'group' => 'Taxonomy'],
		];
	}

	#[\Override]
	public function value(DbObject $item, string $key, array $args = []): ?string
	{
		if ('taxonomy' !== $key) {
			return null;
		}
		$objectId = (int) ($item->getId() ?? 0);
		$taxonomySlug = trim((string) ($args[0] ?? ''));
		if ($objectId <= 0 || '' === $taxonomySlug) {
			return null;
		}
		$siteId = (int) $item->getSiteId();
		$cacheKey = $objectId.':'.$taxonomySlug.':'.$siteId;
		if (!isset($this->cache[$cacheKey])) {
			$this->prefetch([$objectId], $taxonomySlug, $siteId);
		}

		return $this->cache[$cacheKey] ?? '';
	}
}
