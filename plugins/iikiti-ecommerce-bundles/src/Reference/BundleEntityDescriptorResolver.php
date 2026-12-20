<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityDescriptorResolverInterface;
use iikiti\CMS\Content\Reference\EntityRef;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

final class BundleEntityDescriptorResolver implements EntityDescriptorResolverInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-ecommerce-bundles';
	}

	public function getSupportedTypes(): array
	{
		return ['product_bundle', 'merchandising_rule'];
	}

	public function resolveBatch(string $type, array $ids, ?int $siteId = null): array
	{
		$numericIds = [];
		foreach ($ids as $id) {
			if (ctype_digit($id)) {
				$numericIds[] = (int) $id;
			}
		}
		if ([] === $numericIds) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$result = [];

		$where = ['id IN (:ids)'];
		$params = ['ids' => array_values(array_unique($numericIds))];
		$paramTypes = ['ids' => ArrayParameterType::INTEGER];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$paramTypes['siteId'] = ParameterType::INTEGER;
		}
		$whereSql = implode(' AND ', $where);

		if ('product_bundle' === $type) {
			$table = $this->tableResolver->resolve('ecommerce_bundles');
			$rows = $conn->fetchAllAssociative(
				"SELECT id, site_id, product_id FROM {$table} WHERE {$whereSql}",
				$params,
				$paramTypes,
			);
			foreach ($rows as $row) {
				$id = (string) (int) $row['id'];
				$result[$id] = new EntityRef(
					type: 'product_bundle',
					id: $id,
					siteId: (int) $row['site_id'],
					label: "Bundle #{$id}",
					status: 'active',
					isLive: true,
					exists: true,
					adminUrl: "#/ecommerce/products?id={$row['product_id']}",
				);
			}
		} elseif ('merchandising_rule' === $type) {
			$table = $this->tableResolver->resolve('ecommerce_merchandising_rules');
			$rows = $conn->fetchAllAssociative(
				"SELECT id, site_id, enabled FROM {$table} WHERE {$whereSql}",
				$params,
				$paramTypes,
			);
			foreach ($rows as $row) {
				$id = (string) (int) $row['id'];
				$enabled = (bool) ($row['enabled'] ?? true);
				$result[$id] = new EntityRef(
					type: 'merchandising_rule',
					id: $id,
					siteId: (int) $row['site_id'],
					label: "Merchandising Rule #{$id}",
					status: $enabled ? 'active' : 'disabled',
					isLive: $enabled,
					exists: true,
					adminUrl: '#/ecommerce/products',
				);
			}
		}

		return $result;
	}

	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		return null;
	}
}
