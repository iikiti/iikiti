<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\MerchandisingRule;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;

/**
 * Extracts product dependency edges from `ProductBundle`, `BundleComponent`
 * (using `component_variant_id`), and `MerchandisingRule`.
 */
final class BundleReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getKey(): string
	{
		return 'plugin_ecommerce_bundles';
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-ecommerce-bundles';
	}

	public function getSupportedSourceTypes(): array
	{
		return ['product_bundle', 'merchandising_rule'];
	}

	public function getSourceEntityClasses(): array
	{
		return [ProductBundle::class, BundleComponent::class, MerchandisingRule::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if ($entity instanceof ProductBundle && null !== $entity->getId()) {
			return [
				'sourceType' => 'product_bundle',
				'sourceId' => (string) $entity->getId(),
				'siteId' => $entity->getSiteId(),
			];
		}

		if ($entity instanceof BundleComponent) {
			return [
				'sourceType' => 'product_bundle',
				'sourceId' => (string) $entity->getBundleId(),
				'siteId' => $entity->getSiteId(),
			];
		}

		if ($entity instanceof MerchandisingRule && null !== $entity->getId()) {
			return [
				'sourceType' => 'merchandising_rule',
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

		if ('product_bundle' === $sourceType) {
			$bundlesTable = $this->tableResolver->resolve('ecommerce_bundles');
			$componentsTable = $this->tableResolver->resolve('ecommerce_bundle_components');
			$bundle = $conn->fetchAssociative(
				"SELECT id, product_id FROM {$bundlesTable} WHERE id = :id",
				['id' => $id],
			);
			if (false === $bundle) {
				return [];
			}

			$edges = [];
			if (isset($bundle['product_id']) && (int) $bundle['product_id'] > 0) {
				$edges[] = new ExtractedReference('product', (string) (int) $bundle['product_id'], 'bundle_component', 'product_id');
			}

			$components = $conn->fetchAllAssociative(
				"SELECT id, component_variant_id FROM {$componentsTable} WHERE bundle_id = :bid",
				['bid' => $id],
			);
			$variantIds = array_values(array_unique(array_map(
				static fn (array $c): int => (int) $c['component_variant_id'],
				$components,
			)));
			$variantToProduct = $this->resolveVariantProductIds($variantIds, $variantsTable);

			foreach ($components as $comp) {
				$vid = (int) $comp['component_variant_id'];
				$productId = $variantToProduct[$vid] ?? null;
				if (null !== $productId) {
					$edges[] = new ExtractedReference(
						'product',
						(string) $productId,
						'bundle_component',
						sprintf('components[%d].component_variant_id', (int) $comp['id']),
					);
				}
			}

			return $edges;
		}

		if ('merchandising_rule' === $sourceType) {
			$rulesTable = $this->tableResolver->resolve('ecommerce_merchandising_rules');
			$raw = $conn->fetchOne(
				"SELECT target_variant_ids_json FROM {$rulesTable} WHERE id = :id",
				['id' => $id],
			);
			if (!is_string($raw) || '' === $raw) {
				return [];
			}
			$decoded = json_decode($raw, true);
			if (!is_array($decoded)) {
				return [];
			}
			$variantIds = array_values(array_unique(array_filter(
				array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $decoded),
				static fn (int $v): bool => $v > 0,
			)));
			$variantToProduct = $this->resolveVariantProductIds($variantIds, $variantsTable);

			$edges = [];
			foreach ($variantIds as $idx => $vid) {
				$productId = $variantToProduct[$vid] ?? null;
				if (null !== $productId) {
					$edges[] = new ExtractedReference(
						'product',
						(string) $productId,
						'bundle_component',
						sprintf('target_variant_ids[%d]', $idx),
					);
				}
			}

			return $edges;
		}

		return [];
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$tables = [
			'product_bundle' => $this->tableResolver->resolve('ecommerce_bundles'),
			'merchandising_rule' => $this->tableResolver->resolve('ecommerce_merchandising_rules'),
		];

		foreach ($tables as $type => $table) {
			if (!in_array($conn->fetchOne('SELECT to_regclass(:t) IS NOT NULL', ['t' => $table]), [true, 1, '1', 't', 'true'], true)) {
				continue;
			}
			$lastId = 0;
			while (true) {
				$where = ['id > :lastId'];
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
						'sourceType' => $type,
						'sourceId' => (string) $lastId,
						'siteId' => (int) $row['site_id'],
					];
				}
			}
		}
	}

	/**
	 * @param list<int> $variantIds
	 *
	 * @return array<int, int>
	 */
	private function resolveVariantProductIds(array $variantIds, string $variantsTable): array
	{
		if ([] === $variantIds) {
			return [];
		}

		$rows = $this->entityManager->getConnection()->fetchAllAssociative(
			"SELECT id, product_id FROM {$variantsTable} WHERE id IN (:ids)",
			['ids' => $variantIds],
			['ids' => ArrayParameterType::INTEGER],
		);

		$map = [];
		foreach ($rows as $row) {
			$map[(int) $row['id']] = (int) $row['product_id'];
		}

		return $map;
	}
}
