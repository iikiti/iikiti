<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Template\Rule;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Web\Template\TemplateResolutionContext;
use iikiti\CMS\Web\Template\TemplateRuleInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Matches when the target object is assigned to a given taxonomy term ID (or slug).
 */
#[AutoconfigureTag('iikiti.cms.template_rule')]
final readonly class TaxonomyTermRule implements TemplateRuleInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getName(): string
	{
		return 'taxonomy_term';
	}

	#[\Override]
	public function matches(array $config, TemplateResolutionContext $context): bool
	{
		if (!$context->object instanceof DbObject || null === $context->object->getId()) {
			return false;
		}
		$termId = isset($config['term_id']) && is_numeric($config['term_id']) ? (int) $config['term_id'] : 0;
		$termSlug = is_string($config['term_slug'] ?? null) ? trim($config['term_slug']) : '';
		$taxonomySlug = is_string($config['taxonomy_slug'] ?? null) ? trim($config['taxonomy_slug']) : '';
		if ($termId <= 0 && '' === $termSlug) {
			return false;
		}

		$conn = $this->entityManager->getConnection();
		$ottTable = $this->tableNames->resolve('object_taxonomy_terms');
		$objTable = $this->tableNames->resolve('object_lookup');
		$siteId = null !== $context->site && null !== $context->site->getId() ?
			(int) $context->site->getId() :
			(int) $context->object->getSiteId();
		$params = [
			'objId' => (int) $context->object->getId(),
			'siteId' => $siteId,
		];

		if ($termId > 0) {
			$sql = sprintf('SELECT 1 FROM %s ott', $ottTable);
			if ('' !== $taxonomySlug) {
				$sql .= sprintf(' INNER JOIN %s tax ON tax.id = ott.taxonomy_id', $objTable);
			}
			$sql .= ' WHERE ott.object_id = :objId AND ott.term_id = :termId';
			$params['termId'] = $termId;
			if ('' !== $taxonomySlug) {
				$sql .= ' AND tax.taxonomy_slug = :taxSlug AND (tax.site_id = :siteId OR tax.site_id = 0)';
				$params['taxSlug'] = $taxonomySlug;
			}
			$sql .= ' AND (ott.site_id = :siteId OR ott.site_id = 0) LIMIT 1';
		} else {
			$sql = sprintf('SELECT 1 FROM %s ott INNER JOIN %s t ON t.id = ott.term_id', $ottTable, $objTable);
			if ('' !== $taxonomySlug) {
				$sql .= sprintf(' INNER JOIN %s tax ON tax.id = ott.taxonomy_id', $objTable);
			}
			$sql .= ' WHERE ott.object_id = :objId AND t.term_slug = :termSlug';
			$params['termSlug'] = $termSlug;
			if ('' !== $taxonomySlug) {
				$sql .= ' AND tax.taxonomy_slug = :taxSlug AND (tax.site_id = :siteId OR tax.site_id = 0)';
				$params['taxSlug'] = $taxonomySlug;
			}
			$sql .= ' AND (ott.site_id = :siteId OR ott.site_id = 0) LIMIT 1';
		}

		return false !== $conn->fetchOne($sql, $params);
	}
}
