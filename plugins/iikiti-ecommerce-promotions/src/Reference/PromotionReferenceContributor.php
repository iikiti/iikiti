<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Reference;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommercePromotions\Entity\PriceListEntry;
use iikiti\Extension\EcommercePromotions\Entity\Promotion;

/**
 * Extracts product/variant targeting references from `PriceListEntry` (resolving
 * `site_id` from the parent `ecommerce_price_lists` row) and `Promotion`.
 */
final class PromotionReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getKey(): string
	{
		return 'plugin_ecommerce_promotions';
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-ecommerce-promotions';
	}

	public function getSupportedSourceTypes(): array
	{
		return ['price_list_entry', 'promotion'];
	}

	public function getSourceEntityClasses(): array
	{
		return [PriceListEntry::class, Promotion::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if ($entity instanceof PriceListEntry && null !== $entity->getId()) {
			$siteId = $this->resolvePriceListSiteId($entity->getPriceListId());

			return [
				'sourceType' => 'price_list_entry',
				'sourceId' => (string) $entity->getId(),
				'siteId' => $siteId,
			];
		}

		if ($entity instanceof Promotion && null !== $entity->getId()) {
			return [
				'sourceType' => 'promotion',
				'sourceId' => (string) $entity->getId(),
				'siteId' => $entity->getSiteId(),
			];
		}

		return null;
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		$id = (int) $sourceId;
		if ($id <= 0) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$variantsTable = $this->tableResolver->resolve('ecommerce_product_variants');

		if ('price_list_entry' === $sourceType) {
			$entriesTable = $this->tableResolver->resolve('ecommerce_price_list_entries');
			$row = $conn->fetchAssociative(
				"SELECT id, scope_type, scope_id, variant_id FROM {$entriesTable} WHERE id = :id",
				['id' => $id],
			);
			if (false === $row) {
				return [];
			}

			$scopeType = (string) ($row['scope_type'] ?? '');
			$scopeId = $row['scope_id'] ?? null;
			$variantId = $row['variant_id'] ?? null;

			if (PriceListEntry::SCOPE_PRODUCT === $scopeType && null !== $scopeId && (int) $scopeId > 0) {
				return [new ExtractedReference('product', (string) (int) $scopeId, 'price_list_target', 'scope_id')];
			}
			if (PriceListEntry::SCOPE_VARIANT === $scopeType) {
				$vid = (int) ($variantId ?? $scopeId ?? 0);
				if ($vid > 0) {
					$pid = $conn->fetchOne("SELECT product_id FROM {$variantsTable} WHERE id = :vid", ['vid' => $vid]);
					if (false !== $pid && is_numeric($pid)) {
						return [new ExtractedReference('product', (string) (int) $pid, 'price_list_target', 'variant_id')];
					}
				}
			}

			return [];
		}

		if ('promotion' === $sourceType) {
			$promosTable = $this->tableResolver->resolve('ecommerce_promotions');
			$row = $conn->fetchAssociative(
				"SELECT rules_json, actions_json FROM {$promosTable} WHERE id = :id",
				['id' => $id],
			);
			if (false === $row) {
				return [];
			}

			$edges = [];
			foreach (['rules_json', 'actions_json'] as $col) {
				$raw = $row[$col] ?? null;
				$decoded = is_string($raw) ? json_decode($raw, true) : $raw;
				if (is_array($decoded)) {
					$this->extractProductIds($decoded, $col, $edges);
				}
			}

			return $edges;
		}

		return [];
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();

		// PriceListEntry joined to parent PriceList for site_id
		$entriesTable = $this->tableResolver->resolve('ecommerce_price_list_entries');
		$listsTable = $this->tableResolver->resolve('ecommerce_price_lists');
		if (in_array($conn->fetchOne('SELECT to_regclass(:t) IS NOT NULL', ['t' => $entriesTable]), [true, 1, '1', 't', 'true'], true)) {
			$lastId = 0;
			while (true) {
				$where = ['e.id > :lastId'];
				$params = ['lastId' => $lastId];
				if (null !== $siteId) {
					$where[] = 'l.site_id = :siteId';
					$params['siteId'] = $siteId;
				}
				$rows = $conn->fetchAllAssociative(
					sprintf(
						'SELECT e.id, l.site_id FROM %s e INNER JOIN %s l ON l.id = e.price_list_id WHERE %s ORDER BY e.id ASC LIMIT 100',
						$entriesTable,
						$listsTable,
						implode(' AND ', $where),
					),
					$params,
				);
				if ([] === $rows) {
					break;
				}
				foreach ($rows as $row) {
					$lastId = (int) $row['id'];
					yield [
						'sourceType' => 'price_list_entry',
						'sourceId' => (string) $lastId,
						'siteId' => (int) $row['site_id'],
					];
				}
			}
		}

		$promosTable = $this->tableResolver->resolve('ecommerce_promotions');
		if (in_array($conn->fetchOne('SELECT to_regclass(:t) IS NOT NULL', ['t' => $promosTable]), [true, 1, '1', 't', 'true'], true)) {
			$lastId = 0;
			while (true) {
				$where = ['id > :lastId'];
				$params = ['lastId' => $lastId];
				if (null !== $siteId) {
					$where[] = 'site_id = :siteId';
					$params['siteId'] = $siteId;
				}
				$rows = $conn->fetchAllAssociative(
					sprintf('SELECT id, site_id FROM %s WHERE %s ORDER BY id ASC LIMIT 100', $promosTable, implode(' AND ', $where)),
					$params,
				);
				if ([] === $rows) {
					break;
				}
				foreach ($rows as $row) {
					$lastId = (int) $row['id'];
					yield [
						'sourceType' => 'promotion',
						'sourceId' => (string) $lastId,
						'siteId' => (int) $row['site_id'],
					];
				}
			}
		}
	}

	private function resolvePriceListSiteId(int $priceListId): int
	{
		$listsTable = $this->tableResolver->resolve('ecommerce_price_lists');
		$siteId = $this->entityManager->getConnection()->fetchOne(
			"SELECT site_id FROM {$listsTable} WHERE id = :id",
			['id' => $priceListId],
		);

		return false !== $siteId && is_numeric($siteId) ? (int) $siteId : 0;
	}

	/**
	 * @param array<mixed>             $data
	 * @param list<ExtractedReference> $edges
	 */
	private function extractProductIds(array $data, string $basePath, array &$edges): void
	{
		foreach ($data as $key => $val) {
			$path = sprintf('%s.%s', $basePath, (string) $key);
			if (('productId' === $key || 'product_id' === $key) && is_numeric($val) && (int) $val > 0) {
				$edges[] = new ExtractedReference('product', (string) (int) $val, 'promotion_target', $path);
			} elseif (('productIds' === $key || 'product_ids' === $key) && is_array($val)) {
				foreach ($val as $pid) {
					if (is_numeric($pid) && (int) $pid > 0) {
						$edges[] = new ExtractedReference('product', (string) (int) $pid, 'promotion_target', $path);
					}
				}
			} elseif (is_array($val)) {
				$this->extractProductIds($val, $path, $edges);
			}
		}
	}
}
