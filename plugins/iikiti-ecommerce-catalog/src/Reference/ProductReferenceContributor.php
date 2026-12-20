<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Reference;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\LinkGraph\CoreContentLinkExtractor;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Content\Reference\ReferenceContributorRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCatalog\Entity\Product;

final class ProductReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly CoreContentLinkExtractor $linkExtractor,
		private readonly ReferenceContributorRegistry $registry,
	) {
	}

	public function getKey(): string
	{
		return 'plugin_ecommerce_catalog';
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-ecommerce-catalog';
	}

	public function getSupportedSourceTypes(): array
	{
		return ['product'];
	}

	public function getSourceEntityClasses(): array
	{
		return [Product::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if (!$entity instanceof Product || null === $entity->getId()) {
			return null;
		}

		return [
			'sourceType' => 'product',
			'sourceId' => (string) $entity->getId(),
			'siteId' => (int) $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (!$entity instanceof Product) {
			$entity = $this->entityManager->find(Product::class, (int) $sourceId);
		}
		if (!$entity instanceof Product || null === $entity->getId()) {
			return [];
		}

		$edges = [];
		$featuredAssetId = $entity->getFeaturedAssetId();
		if (null !== $featuredAssetId && $featuredAssetId > 0) {
			$edges[] = new ExtractedReference(
				targetType: 'digital_asset',
				targetId: (string) $featuredAssetId,
				relationType: 'embed',
				fieldPath: 'ecom_featured_asset_id',
			);
		}

		$description = $entity->getProperties()->get('description')?->getValue();
		if (is_string($description) && '' !== trim($description)) {
			foreach ($this->linkExtractor->extractAnchorsFromHtml($description) as $anchor) {
				$href = trim($anchor['href']);
				if (!str_starts_with($href, '/')) {
					continue;
				}
				$path = UriHelper::extractPath($href);
				if (null === $path || '' === $path || '/' === $path) {
					continue;
				}
				$targetKey = ltrim($path, '/');
				$ref = $this->registry->resolveInternalPath($targetKey, $siteId);
				if (null !== $ref) {
					$edges[] = new ExtractedReference($ref->type, $ref->id, 'link', 'description.link', targetKey: $targetKey);
				} else {
					$edges[] = new ExtractedReference('internal_path', $targetKey, 'link', 'description.link', isBroken: true, brokenReason: 'target_not_found', targetKey: $targetKey);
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
			$where = ["LOWER(type) = 'product'", 'id > :lastId'];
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
					'sourceType' => 'product',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}
}
