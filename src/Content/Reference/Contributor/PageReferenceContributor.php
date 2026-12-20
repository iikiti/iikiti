<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Page;

/**
 * Extracts cross-entity references from `Page` entities (parent page, template,
 * and block-tree internal links, menus, queries, forms, and bundles).
 */
final class PageReferenceContributor implements ReferenceContributorInterface
{
	/** @var list<string> */
	private const BLOCK_PROPERTIES = [
		'dynamic_blocks',
		'dynamic_blocks_draft',
		'dynamic_blocks_locales',
		'dynamic_blocks_draft_locales',
	];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly BlockTreeReferenceExtractor $blockExtractor,
	) {
	}

	public function getKey(): string
	{
		return 'core_page';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return ['page'];
	}

	public function getSourceEntityClasses(): array
	{
		return [Page::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if (!$entity instanceof Page || null === $entity->getId()) {
			return null;
		}

		return [
			'sourceType' => 'page',
			'sourceId' => (string) $entity->getId(),
			'siteId' => (int) $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (!$entity instanceof Page) {
			$entity = $this->entityManager->getRepository(Page::class)->findOneBy(
				['id' => (int) $sourceId],
				null,
			);
			// Ensure we load draft/unpublished pages without site/publish filters.
			if (!$entity instanceof Page) {
				$entity = $this->entityManager->find(Page::class, (int) $sourceId);
			}
		}
		if (!$entity instanceof Page || null === $entity->getId()) {
			return [];
		}

		$pageId = (int) $entity->getId();
		$edges = [];

		$parentId = $entity->getParentId();
		if (null !== $parentId && $parentId > 0) {
			$edges[] = new ExtractedReference(
				targetType: 'page',
				targetId: (string) $parentId,
				relationType: 'parent',
				fieldPath: 'page_parent_id',
			);
		}

		$templateId = $entity->getProperties()->get('template_id')?->getValue();
		if (is_numeric($templateId) && (int) $templateId > 0) {
			$edges[] = new ExtractedReference(
				targetType: 'template',
				targetId: (string) (int) $templateId,
				relationType: 'template',
				fieldPath: 'template_id',
			);
		}

		foreach (self::BLOCK_PROPERTIES as $propName) {
			$raw = $entity->getProperties()->get($propName)?->getValue();
			if (!is_array($raw) || [] === $raw) {
				continue;
			}
			$isDraft = str_contains($propName, '_draft');
			if (str_contains($propName, '_locales')) {
				foreach ($raw as $locale => $tree) {
					if (is_array($tree)) {
						$edges = array_merge($edges, $this->blockExtractor->extractFromTree('page', $pageId, $siteId, $tree, sprintf('%s.%s', $propName, (string) $locale), $isDraft));
					}
				}
			} else {
				$edges = array_merge($edges, $this->blockExtractor->extractFromTree('page', $pageId, $siteId, $raw, $propName, $isDraft));
			}
		}

		return $edges;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('object_lookup');
		$lastId = 0;

		while (true) {
			$where = ["LOWER(type) = 'page'", 'id > :lastId'];
			$params = ['lastId' => $lastId];
			if (null !== $siteId) {
				$where[] = 'site_id = :siteId';
				$params['siteId'] = $siteId;
			}

			$rows = $conn->fetchAllAssociative(
				sprintf('SELECT id, site_id FROM %s WHERE %s ORDER BY id ASC LIMIT 100', $table, implode(' AND ', $where)),
				$params,
			);
			if ([] === $rows) {
				break;
			}

			foreach ($rows as $row) {
				$lastId = (int) $row['id'];
				yield [
					'sourceType' => 'page',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}
}
