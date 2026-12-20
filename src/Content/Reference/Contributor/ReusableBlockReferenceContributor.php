<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ReusableBlock;

/**
 * Extracts outgoing cross-entity references from `ReusableBlock` block trees
 * (excluding `synced_component`, which is federated from `reusable_block_usages`).
 */
final class ReusableBlockReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly BlockTreeReferenceExtractor $blockExtractor,
	) {
	}

	public function getKey(): string
	{
		return 'core_reusable_block';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return ['reusable_block'];
	}

	public function getSourceEntityClasses(): array
	{
		return [ReusableBlock::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if (!$entity instanceof ReusableBlock || null === $entity->getId()) {
			return null;
		}

		return [
			'sourceType' => 'reusable_block',
			'sourceId' => (string) $entity->getId(),
			'siteId' => (int) $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (!$entity instanceof ReusableBlock) {
			$entity = $this->entityManager->find(ReusableBlock::class, (int) $sourceId);
		}
		if (!$entity instanceof ReusableBlock || null === $entity->getId()) {
			return [];
		}

		$edges = [];
		foreach (['blocks' => false, 'blocks_draft' => true] as $propName => $isDraft) {
			$raw = $entity->getProperties()->get($propName)?->getValue();
			if (!is_array($raw) || [] === $raw) {
				continue;
			}
			$edges = array_merge($edges, $this->blockExtractor->extractFromTree('reusable_block', (int) $entity->getId(), $siteId, $raw, $propName, $isDraft));
		}

		return $edges;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('object_lookup');
		$lastId = 0;

		while (true) {
			$where = ["LOWER(type) = 'reusableblock'", 'id > :lastId'];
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
					'sourceType' => 'reusable_block',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}
}
