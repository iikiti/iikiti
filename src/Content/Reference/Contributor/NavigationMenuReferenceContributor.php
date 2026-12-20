<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\NavigationMenuItem;

/**
 * Extracts target object and internal URL references from `NavigationMenu`
 * and its child `NavigationMenuItem` rows.
 */
final class NavigationMenuReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly BlockTreeReferenceExtractor $blockExtractor,
	) {
	}

	public function getKey(): string
	{
		return 'core_navigation_menu';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return ['navigation_menu'];
	}

	public function getSourceEntityClasses(): array
	{
		return [NavigationMenu::class, NavigationMenuItem::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if ($entity instanceof NavigationMenu && null !== $entity->getId()) {
			return [
				'sourceType' => 'navigation_menu',
				'sourceId' => (string) $entity->getId(),
				'siteId' => (int) $entity->getSiteId(),
			];
		}

		if ($entity instanceof NavigationMenuItem) {
			return [
				'sourceType' => 'navigation_menu',
				'sourceId' => (string) $entity->getMenuId(),
				'siteId' => (int) $entity->getSiteId(),
			];
		}

		return null;
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		$menuId = (int) $sourceId;
		if ($menuId <= 0) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('object_lookup');
		$propsTable = $this->tableResolver->resolve('object_properties');

		$items = $conn->fetchAllAssociative(
			'SELECT id, menu_item_type, menu_item_target_id, menu_item_target_type '.
			"FROM {$table} WHERE LOWER(type) = 'navigationmenuitem' AND menu_item_menu_id = :menuId",
			['menuId' => $menuId],
		);

		$edges = [];
		foreach ($items as $item) {
			$itemId = (int) $item['id'];
			$itemType = strtolower((string) ($item['menu_item_type'] ?? ''));
			$targetId = $item['menu_item_target_id'] ?? null;
			$targetType = (string) ($item['menu_item_target_type'] ?? '');
			$fieldPath = sprintf('items[%d]', $itemId);

			if (in_array($itemType, ['object', 'page_tree', 'taxonomy_terms'], true) && null !== $targetId && (int) $targetId > 0) {
				$canonicalType = '' !== $targetType ?
					EntityReferenceTypeAliases::normalize($targetType) :
					($this->lookupDbObjectType((int) $targetId) ?? 'page');
				$edges[] = new ExtractedReference(
					targetType: $canonicalType,
					targetId: (string) (int) $targetId,
					relationType: 'menu_item',
					fieldPath: $fieldPath.'.targetId',
				);
			} elseif ('custom_url' === $itemType) {
				$rawUrl = $conn->fetchOne(
					"SELECT value FROM {$propsTable} WHERE object_id = :oid AND name = 'url'",
					['oid' => $itemId],
				);
				if (is_string($rawUrl)) {
					$decoded = json_decode($rawUrl, true);
					$urls = is_array($decoded) ? $decoded : [$rawUrl];
					foreach ($urls as $locale => $url) {
						if (is_string($url) && str_starts_with(trim($url), '/')) {
							$edge = $this->blockExtractor->resolveInternalLink($url, $siteId, $fieldPath.'.url', null, false);
							if (null !== $edge) {
								$edges[] = $edge;
							}
						}
					}
				}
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
			$where = ["LOWER(type) = 'navigationmenu'", 'id > :lastId'];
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
					'sourceType' => 'navigation_menu',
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
