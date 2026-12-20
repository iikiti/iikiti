<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityDescriptorResolverInterface;
use iikiti\CMS\Content\Reference\EntityRef;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

final class ProductEntityDescriptorResolver implements EntityDescriptorResolverInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-ecommerce-catalog';
	}

	public function getSupportedTypes(): array
	{
		return ['product'];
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
		$lookup = $this->tableResolver->resolve('object_lookup');
		$props = $this->tableResolver->resolve('object_properties');
		$cps = $this->tableResolver->resolve('content_publishing_states');

		$where = ["LOWER(ol.type) = 'product'", 'ol.id IN (:ids)'];
		$params = ['ids' => array_values(array_unique($numericIds))];
		$paramTypes = ['ids' => ArrayParameterType::INTEGER];
		if (null !== $siteId) {
			$where[] = 'ol.site_id = :siteId';
			$params['siteId'] = $siteId;
			$paramTypes['siteId'] = ParameterType::INTEGER;
		}
		$rows = $conn->fetchAllAssociative(
			'SELECT ol.id, ol.site_id, ol.ecom_slug, ol.is_published, ol.publish_state, p_title.value AS prop_title, cps.is_live, cps.lifecycle_state '.
			"FROM {$lookup} ol ".
			"LEFT JOIN {$props} p_title ON p_title.object_id = ol.id AND p_title.name = 'title' AND p_title.secret = false ".
			"LEFT JOIN {$cps} cps ON cps.object_id = ol.id ".
			'WHERE '.implode(' AND ', $where),
			$params,
			$paramTypes,
		);

		$result = [];
		foreach ($rows as $row) {
			$id = (string) (int) $row['id'];
			$slug = is_string($row['ecom_slug'] ?? null) ? $row['ecom_slug'] : null;
			$label = $this->decodeScalar($row['prop_title'] ?? null) ?? $slug ?? "Product #{$id}";
			$hasCps = null !== ($row['lifecycle_state'] ?? null);
			if ($hasCps) {
				$status = (string) $row['lifecycle_state'];
				$isLive = (bool) $row['is_live'];
			} elseif (null !== ($row['publish_state'] ?? null) || null !== ($row['is_published'] ?? null)) {
				$status = is_string($row['publish_state'] ?? null) && '' !== $row['publish_state'] ?
					$row['publish_state'] :
					((bool) ($row['is_published'] ?? false) ? 'published' : 'draft');
				$isLive = (bool) ($row['is_published'] ?? false);
			} else {
				$status = 'active';
				$isLive = true;
			}

			$result[$id] = new EntityRef(
				type: 'product',
				id: $id,
				siteId: (int) $row['site_id'],
				label: $label,
				slug: $slug,
				path: null !== $slug ? "/products/{$slug}" : null,
				status: $status,
				isLive: $isLive,
				exists: true,
				adminUrl: "#/ecommerce/products?id={$id}",
			);
		}

		return $result;
	}

	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		$slug = $key;
		if (str_starts_with($slug, '/products/')) {
			$slug = substr($slug, strlen('/products/'));
		}
		$slug = trim($slug, '/');
		if ('' === $slug) {
			return null;
		}

		$conn = $this->entityManager->getConnection();
		$lookup = $this->tableResolver->resolve('object_lookup');
		$id = $conn->fetchOne(
			"SELECT id FROM {$lookup} WHERE LOWER(type) = 'product' AND site_id = :siteId AND ecom_slug = :slug LIMIT 1",
			['siteId' => $siteId, 'slug' => $slug],
		);
		if (false === $id || !is_numeric($id)) {
			return null;
		}

		$batch = $this->resolveBatch('product', [(string) (int) $id], $siteId);

		return $batch[(string) (int) $id] ?? null;
	}

	private function decodeScalar(mixed $raw): ?string
	{
		if (!is_string($raw) || '' === trim($raw)) {
			return null;
		}
		$decoded = json_decode($raw, true);
		if (is_string($decoded) && '' !== trim($decoded)) {
			return trim($decoded);
		}
		if (is_array($decoded)) {
			foreach ($decoded as $v) {
				if (is_string($v) && '' !== trim($v)) {
					return trim($v);
				}
			}
		}

		return trim($raw, "\" \t\n\r");
	}
}
