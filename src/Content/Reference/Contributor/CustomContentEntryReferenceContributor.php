<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\LinkGraph\CoreContentLinkExtractor;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;

/**
 * Extracts relation, taxonomy, richtext/url link, and block-tree references
 * from `CustomContentEntry` instances.
 */
final class CustomContentEntryReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly BlockTreeReferenceExtractor $blockExtractor,
		private readonly CoreContentLinkExtractor $linkExtractor,
	) {
	}

	public function getKey(): string
	{
		return 'core_custom_content_entry';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return ['custom_content_entry'];
	}

	public function getSourceEntityClasses(): array
	{
		return [CustomContentEntry::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if (!$entity instanceof CustomContentEntry || null === $entity->getId()) {
			return null;
		}

		return [
			'sourceType' => 'custom_content_entry',
			'sourceId' => (string) $entity->getId(),
			'siteId' => (int) $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (!$entity instanceof CustomContentEntry) {
			$entity = $this->entityManager->find(CustomContentEntry::class, (int) $sourceId);
		}
		if (!$entity instanceof CustomContentEntry || null === $entity->getId()) {
			return [];
		}

		$entryId = (int) $entity->getId();
		$edges = [];

		$ctSlug = $entity->getContentTypeSlug();
		if ('' !== $ctSlug) {
			$ct = $this->entityManager->getRepository(ContentTypeDefinition::class)->findOneBy(
				['slug' => $ctSlug, 'site' => $siteId],
			) ?? $this->entityManager->getRepository(ContentTypeDefinition::class)->findOneBy(
				['slug' => $ctSlug, 'site' => 0],
			);
			$schema = $ct?->getProperties()->get('field_schema')?->getValue();
			if (is_array($schema)) {
				foreach ($schema as $fieldDef) {
					if (!is_array($fieldDef)) {
						continue;
					}
					$name = is_string($fieldDef['name'] ?? null) ? $fieldDef['name'] : '';
					$type = is_string($fieldDef['type'] ?? null) ? strtolower($fieldDef['type']) : '';
					if ('' === $name) {
						continue;
					}
					$val = $entity->getProperties()->get($name)?->getValue();
					if (null === $val) {
						continue;
					}

					if ('relation' === $type) {
						$ids = is_array($val) ? $val : [$val];
						foreach ($ids as $relId) {
							if (is_numeric($relId) && (int) $relId > 0) {
								$targetType = $this->lookupDbObjectType((int) $relId);
								$edges[] = new ExtractedReference(
									targetType: $targetType ?? 'page',
									targetId: (string) (int) $relId,
									relationType: 'relation_field',
									fieldPath: 'field.'.$name,
									isBroken: null === $targetType,
									brokenReason: null === $targetType ? 'target_not_found' : null,
								);
							}
						}
					} elseif ('taxonomy' === $type) {
						$ids = is_array($val) ? $val : [$val];
						foreach ($ids as $termId) {
							if (is_numeric($termId) && (int) $termId > 0) {
								$edges[] = new ExtractedReference(
									targetType: 'taxonomy_term',
									targetId: (string) (int) $termId,
									relationType: 'relation_field',
									fieldPath: 'field.'.$name,
								);
							}
						}
					} elseif ('richtext' === $type && is_string($val) && '' !== trim($val)) {
						foreach ($this->linkExtractor->extractAnchorsFromHtml($val) as $anchor) {
							$edge = $this->blockExtractor->resolveInternalLink($anchor['href'], $siteId, 'field.'.$name, null, false);
							if (null !== $edge) {
								$edges[] = $edge;
							}
						}
					} elseif ('url' === $type && is_string($val) && str_starts_with(trim($val), '/')) {
						$edge = $this->blockExtractor->resolveInternalLink($val, $siteId, 'field.'.$name, null, false);
						if (null !== $edge) {
							$edges[] = $edge;
						}
					}
				}
			}
		}

		foreach (['blocks' => false, 'dynamic_blocks' => false, 'dynamic_blocks_draft' => true] as $propName => $isDraft) {
			$raw = $entity->getProperties()->get($propName)?->getValue();
			if (is_array($raw) && [] !== $raw) {
				$edges = array_merge($edges, $this->blockExtractor->extractFromTree('custom_content_entry', $entryId, $siteId, $raw, $propName, $isDraft));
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
			$where = ["LOWER(type) = 'customcontententry'", 'id > :lastId'];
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
					'sourceType' => 'custom_content_entry',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}

	private function lookupDbObjectType(int $id): ?string
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('object_lookup');
		$raw = $conn->fetchOne("SELECT type FROM {$table} WHERE id = :id", ['id' => $id]);

		return is_string($raw) && '' !== $raw ? EntityReferenceTypeAliases::normalize($raw) : null;
	}
}
