<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Query;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Resolves `fn:taxonomy:<slug>` query bindings to a comma-separated list of
 * assigned term names for the rendered object.
 */
#[AutoconfigureTag('iikiti.cms.query_field')]
final readonly class TaxonomyQueryFieldFunction implements QueryFieldFunctionInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
	) {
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

		$conn = $this->entityManager->getConnection();
		$rows = $conn->fetchFirstColumn(
			sprintf(
				'SELECT COALESCE(p.value #>> \'{}\', t.term_slug) '.
				'FROM %s ott '.
				'INNER JOIN %s t ON t.id = ott.term_id '.
				'INNER JOIN %s tax ON tax.id = ott.taxonomy_id '.
				'LEFT JOIN %s p ON p.object_id = t.id AND p.name = \'name\' '.
				'WHERE ott.object_id = :objId AND tax.taxonomy_slug = :taxSlug '.
				'ORDER BY t.term_position ASC, t.id ASC',
				$this->tableNames->resolve('object_taxonomy_terms'),
				$this->tableNames->resolve('object_lookup'),
				$this->tableNames->resolve('object_lookup'),
				$this->tableNames->resolve('object_properties'),
			),
			['objId' => $objectId, 'taxSlug' => $taxonomySlug],
		);

		return [] !== $rows ? implode(', ', array_map('strval', $rows)) : '';
	}
}
