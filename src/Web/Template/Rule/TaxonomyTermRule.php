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
		if ($termId <= 0 && '' === $termSlug) {
			return false;
		}

		$conn = $this->entityManager->getConnection();
		$sql = $termId > 0
			? sprintf('SELECT 1 FROM %s WHERE object_id = :objId AND term_id = :termId LIMIT 1', $this->tableNames->resolve('object_taxonomy_terms'))
			: sprintf(
				'SELECT 1 FROM %s ott INNER JOIN %s t ON t.id = ott.term_id WHERE ott.object_id = :objId AND t.term_slug = :termSlug LIMIT 1',
				$this->tableNames->resolve('object_taxonomy_terms'),
				$this->tableNames->resolve('object_lookup'),
			);
		$params = ['objId' => (int) $context->object->getId()];
		if ($termId > 0) {
			$params['termId'] = $termId;
		} else {
			$params['termSlug'] = $termSlug;
		}

		return false !== $conn->fetchOne($sql, $params);
	}
}
