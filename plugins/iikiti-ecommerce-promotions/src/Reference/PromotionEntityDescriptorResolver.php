<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityDescriptorResolverInterface;
use iikiti\CMS\Content\Reference\EntityRef;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

final class PromotionEntityDescriptorResolver implements EntityDescriptorResolverInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-ecommerce-promotions';
	}

	public function getSupportedTypes(): array
	{
		return ['price_list_entry', 'promotion'];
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

		if ('promotion' === $type) {
			$table = $this->tableResolver->resolve('ecommerce_promotions');
			$where = ['id IN (:ids)'];
			$params = ['ids' => array_values(array_unique($numericIds))];
			$paramTypes = ['ids' => ArrayParameterType::INTEGER];
			if (null !== $siteId) {
				$where[] = 'site_id = :siteId';
				$params['siteId'] = $siteId;
				$paramTypes['siteId'] = ParameterType::INTEGER;
			}
			$rows = $conn->fetchAllAssociative(
				"SELECT id, site_id, name, enabled FROM {$table} WHERE ".implode(' AND ', $where),
				$params,
				$paramTypes,
			);
			foreach ($rows as $row) {
				$id = (string) (int) $row['id'];
				$enabled = (bool) ($row['enabled'] ?? true);
				$result[$id] = new EntityRef(
					type: 'promotion',
					id: $id,
					siteId: (int) $row['site_id'],
					label: (string) ($row['name'] ?? "Promotion #{$id}"),
					status: $enabled ? 'active' : 'disabled',
					isLive: $enabled,
					exists: true,
					adminUrl: '#/ecommerce/products',
				);
			}
		} elseif ('price_list_entry' === $type) {
			$entriesTable = $this->tableResolver->resolve('ecommerce_price_list_entries');
			$listsTable = $this->tableResolver->resolve('ecommerce_price_lists');
			$where = ['e.id IN (:ids)'];
			$params = ['ids' => array_values(array_unique($numericIds))];
			$paramTypes = ['ids' => ArrayParameterType::INTEGER];
			if (null !== $siteId) {
				$where[] = 'l.site_id = :siteId';
				$params['siteId'] = $siteId;
				$paramTypes['siteId'] = ParameterType::INTEGER;
			}
			$rows = $conn->fetchAllAssociative(
				"SELECT e.id, l.site_id, l.name AS list_name FROM {$entriesTable} e ".
				"INNER JOIN {$listsTable} l ON l.id = e.price_list_id ".
				'WHERE '.implode(' AND ', $where),
				$params,
				$paramTypes,
			);
			foreach ($rows as $row) {
				$id = (string) (int) $row['id'];
				$result[$id] = new EntityRef(
					type: 'price_list_entry',
					id: $id,
					siteId: (int) $row['site_id'],
					label: sprintf('Price List Entry #%s (%s)', $id, (string) ($row['list_name'] ?? 'Price List')),
					status: 'active',
					isLive: true,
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
