<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Federated;

use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\FederatedUsageProviderInterface;
use iikiti\CMS\Repository\DigitalAssetUsageRepository;

/**
 * Bridges the existing `digital_asset_usages` table into unified impact reports
 * without duplicating asset reference edges in `entity_references`.
 */
final class DigitalAssetUsageFederatedProvider implements FederatedUsageProviderInterface
{
	public function __construct(
		private readonly DigitalAssetUsageRepository $usages,
	) {
	}

	public function getKey(): string
	{
		return 'federated_digital_asset_usages';
	}

	public function getSupportedTargetTypes(): array
	{
		return ['digital_asset'];
	}

	public function findInbound(string $targetType, string $targetId, ?int $siteId, int $limit, int $offset): array
	{
		if (!ctype_digit($targetId)) {
			return [];
		}

		$rows = $this->usages->findByAssetId((int) $targetId);
		if (null !== $siteId) {
			$rows = array_values(array_filter(
				$rows,
				static fn ($r): bool => (int) $r->getSiteId() === $siteId,
			));
		}

		$sliced = array_slice($rows, max(0, $offset), max(1, min(200, $limit)));
		$out = [];
		foreach ($sliced as $row) {
			$out[] = [
				'source_type' => EntityReferenceTypeAliases::normalize($row->getContextType()),
				'source_id' => (string) $row->getContextId(),
				'source_site_id' => (int) $row->getSiteId(),
				'site_id' => (int) $row->getSiteId(),
				'relation_type' => 'embed',
				'field_path' => $row->getFieldPath(),
				'is_draft' => $row->isDraft(),
				'is_broken' => false,
				'broken_reason' => null,
				'federated' => true,
			];
		}

		return $out;
	}

	public function countInbound(string $targetType, string $targetId, ?int $siteId): array
	{
		if (!ctype_digit($targetId)) {
			return ['total' => 0, 'live' => 0, 'draft' => 0];
		}

		$rows = $this->usages->findByAssetId((int) $targetId);
		if (null !== $siteId) {
			$rows = array_values(array_filter(
				$rows,
				static fn ($r): bool => (int) $r->getSiteId() === $siteId,
			));
		}

		$live = 0;
		$draft = 0;
		foreach ($rows as $row) {
			if ($row->isDraft()) {
				++$draft;
			} else {
				++$live;
			}
		}

		return [
			'total' => $live + $draft,
			'live' => $live,
			'draft' => $draft,
		];
	}
}
