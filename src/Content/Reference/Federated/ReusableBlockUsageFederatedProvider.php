<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Federated;

use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\FederatedUsageProviderInterface;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;

/**
 * Bridges the existing `reusable_block_usages` table into unified impact reports
 * without duplicating synced-component edges in `entity_references`.
 */
final class ReusableBlockUsageFederatedProvider implements FederatedUsageProviderInterface
{
	public function __construct(
		private readonly ReusableBlockUsageRepository $usages,
	) {
	}

	public function getKey(): string
	{
		return 'federated_reusable_block_usages';
	}

	public function getSupportedTargetTypes(): array
	{
		return ['reusable_block'];
	}

	public function findInbound(string $targetType, string $targetId, ?int $siteId, int $limit, int $offset): array
	{
		if (!ctype_digit($targetId)) {
			return [];
		}

		$rows = $this->usages->findByReusableBlockId((int) $targetId, $siteId);
		$sliced = array_slice($rows, max(0, $offset), max(1, min(200, $limit)));

		$out = [];
		foreach ($sliced as $row) {
			$out[] = [
				'source_type' => EntityReferenceTypeAliases::normalize($row->getContextType()),
				'source_id' => (string) $row->getContextId(),
				'source_site_id' => (int) $row->getSiteId(),
				'site_id' => (int) $row->getSiteId(),
				'relation_type' => 'embed',
				'field_path' => $row->getBlockPath(),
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

		$rows = $this->usages->findByReusableBlockId((int) $targetId, $siteId);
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
