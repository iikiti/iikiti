<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Entity\Object\Template;

/**
 * Extracts block-tree and display/assignment rule references from `Template`
 * and `Shell` entities.
 */
final class TemplateAndShellReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly BlockTreeReferenceExtractor $blockExtractor,
	) {
	}

	public function getKey(): string
	{
		return 'core_template_shell';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return ['template', 'shell'];
	}

	public function getSourceEntityClasses(): array
	{
		return [Template::class, Shell::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if ($entity instanceof Template && null !== $entity->getId()) {
			return [
				'sourceType' => 'template',
				'sourceId' => (string) $entity->getId(),
				'siteId' => (int) $entity->getSiteId(),
			];
		}

		if ($entity instanceof Shell && null !== $entity->getId()) {
			return [
				'sourceType' => 'shell',
				'sourceId' => (string) $entity->getId(),
				'siteId' => (int) $entity->getSiteId(),
			];
		}

		return null;
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		$class = 'shell' === $sourceType ? Shell::class : Template::class;
		if (!$entity instanceof $class) {
			$entity = $this->entityManager->find($class, (int) $sourceId);
		}
		if (!$entity instanceof Template && !$entity instanceof Shell) {
			return [];
		}

		$edges = [];
		$id = (int) $entity->getId();

		foreach (['blocks' => false, 'blocks_draft' => true] as $propName => $isDraft) {
			$raw = $entity->getProperties()->get($propName)?->getValue();
			if (is_array($raw) && [] !== $raw) {
				$edges = array_merge($edges, $this->blockExtractor->extractFromTree($sourceType, $id, $siteId, $raw, $propName, $isDraft));
			}
		}

		$rulesProp = $entity instanceof Template ? 'assignments' : 'display_rules';
		$rules = $entity->getProperties()->get($rulesProp)?->getValue();
		if (is_array($rules)) {
			$this->extractRuleReferences($rules, $rulesProp, $edges);
		}

		return $edges;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('object_lookup');
		$lastId = 0;

		while (true) {
			$where = ["LOWER(type) IN ('template', 'shell')", 'id > :lastId'];
			$params = ['lastId' => $lastId];
			if (null !== $siteId) {
				$where[] = 'site_id = :siteId';
				$params['siteId'] = $siteId;
			}

			$rows = $conn->fetchAllAssociative(
				sprintf('SELECT id, site_id, LOWER(type) AS stype FROM %s WHERE %s ORDER BY id ASC LIMIT 100', $table, implode(' AND ', $where)),
				$params,
			);
			if ([] === $rows) {
				break;
			}

			foreach ($rows as $row) {
				$lastId = (int) $row['id'];
				yield [
					'sourceType' => (string) $row['stype'],
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}

	/**
	 * @param array<mixed>             $rules
	 * @param list<ExtractedReference> $edges
	 */
	private function extractRuleReferences(array $rules, string $basePath, array &$edges): void
	{
		foreach ($rules as $key => $val) {
			$path = sprintf('%s.%s', $basePath, (string) $key);
			if ('pageId' === $key && is_numeric($val) && (int) $val > 0) {
				$edges[] = new ExtractedReference('page', (string) (int) $val, 'template', $path);
			} elseif ('pageIds' === $key && is_array($val)) {
				foreach ($val as $pid) {
					if (is_numeric($pid) && (int) $pid > 0) {
						$edges[] = new ExtractedReference('page', (string) (int) $pid, 'template', $path);
					}
				}
			} elseif ('objectType' === $key && is_string($val) && str_starts_with(strtolower($val), 'ct_')) {
				$edges[] = new ExtractedReference('content_type', substr($val, 3), 'template', $path, targetKey: substr($val, 3));
			} elseif (is_array($val)) {
				$this->extractRuleReferences($val, $path, $edges);
			}
		}
	}
}
