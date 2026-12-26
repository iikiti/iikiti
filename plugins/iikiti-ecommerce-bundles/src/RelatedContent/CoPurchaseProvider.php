<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\RelatedContent;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\RelatedContent\Contract\RelationKind;

/**
 * Contributes frequently-bought-together `goes_with` product candidates from
 * `ecommerce_copurchase_pairs`. Drops products sharing a taxonomy category with
 * the source by default so a bike recommends helmets/pads instead of another bike.
 */
final readonly class CoPurchaseProvider implements RelatedItemsProviderInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private PluginActivationChecker $activationChecker,
		private bool $excludeSameCategory = true,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'copurchase';
	}

	#[\Override]
	public function getRelationKinds(): array
	{
		return [RelationKind::GoesWith];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 30;
	}

	#[\Override]
	public function findCandidates(RelatedQuery $query): array
	{
		if ('product' !== strtolower($query->sourceObjectType)) {
			return [];
		}
		if (!in_array('product', $query->allowedTypes, true)) {
			return [];
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site ||
			!$this->activationChecker->isActiveForSite(EcommerceBundlesBundle::PLUGIN_SLUG, $site) ||
			!$this->activationChecker->isActiveForSite('iikiti-related-content', $site)
		) {
			return [];
		}

		$pairsTable = $this->tableNames->resolve('ecommerce_copurchase_pairs');
		$termsTable = $this->tableNames->resolve('object_taxonomy_terms');
		$sameCategorySql = $this->excludeSameCategory ?
			sprintf(
				' AND NOT EXISTS (SELECT 1 FROM %s st INNER JOIN %s tt ON tt.term_id = st.term_id WHERE st.object_id = cp.product_id AND tt.object_id = cp.related_product_id)',
				$termsTable,
				$termsTable,
			) :
			'';

		try {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT cp.related_product_id AS id, cp.score '.
					'FROM %s cp '.
					'WHERE cp.site_id = :site_id AND cp.product_id = :product_id%s '.
					'ORDER BY cp.score DESC, cp.related_product_id ASC LIMIT :limit',
					$pairsTable,
					$sameCategorySql,
				),
				[
					'site_id' => $query->siteId,
					'product_id' => $query->sourceObjectId,
					'limit' => max(1, $query->limit),
				],
			);
		} catch (\Throwable) {
			return [];
		}

		$candidates = [];
		foreach ($rows as $row) {
			$id = (int) ($row['id'] ?? 0);
			if ($id <= 0) {
				continue;
			}
			$candidates[] = new RelatedCandidate($id, 'product', 'copurchase', (float) ($row['score'] ?? 0.0));
		}

		return $candidates;
	}
}
