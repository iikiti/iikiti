<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\EntityReferenceRepository;
use iikiti\CMS\Repository\Object\SiteRepository;

/**
 * Computes pre-delete, pre-unpublish, pre-rename, and inspection impact reports
 * by combining `entity_references` with federated usage providers.
 */
final class EntityImpactAnalyzer
{
	public function __construct(
		private readonly EntityReferenceRepository $repository,
		private readonly ReferenceContributorRegistry $registry,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ?SiteRepository $siteRepository = null,
	) {
	}

	/**
	 * @param ?list<string> $allowedSourceTypes
	 */
	public function analyze(
		string $targetType,
		string $targetId,
		string $action,
		int $siteId,
		bool $crossSiteAdmin = false,
		int $limit = 50,
		int $offset = 0,
		?array $allowedSourceTypes = null,
	): ImpactReport {
		$normalizedType = EntityReferenceTypeAliases::normalize($targetType);
		$normalizedAction = strtolower(trim($action));
		$boundedLimit = max(1, min(200, $limit));
		$boundedOffset = max(0, $offset);

		$scopeSiteId = $crossSiteAdmin ? null : $siteId;

		$directCounts = $this->repository->countInbound($normalizedType, $targetId, $scopeSiteId, $allowedSourceTypes);
		$totalCount = $directCounts['total'];
		$liveCount = $directCounts['live'];
		$draftCount = $directCounts['draft'];

		$rawRows = $this->repository->findInbound($normalizedType, $targetId, $scopeSiteId, $boundedLimit, $boundedOffset, $allowedSourceTypes);
		$federatedRows = [];
		$priorTotal = $directCounts['total'];
		foreach ($this->registry->getFederatedProviders($normalizedType) as $provider) {
			$fedCounts = $provider->countInbound($normalizedType, $targetId, $scopeSiteId);
			$totalCount += $fedCounts['total'];
			$liveCount += $fedCounts['live'];
			$draftCount += $fedCounts['draft'];

			$remaining = max(0, $boundedLimit - count($rawRows) - count($federatedRows));
			if ($remaining > 0) {
				$providerOffset = max(0, $boundedOffset - $priorTotal);
				if ($providerOffset < $fedCounts['total']) {
					$fedItems = $provider->findInbound($normalizedType, $targetId, $scopeSiteId, $remaining, $providerOffset);
					foreach ($fedItems as $item) {
						if (null !== $allowedSourceTypes) {
							$st = EntityReferenceTypeAliases::normalize((string) ($item['source_type'] ?? ''));
							if (!in_array($st, $allowedSourceTypes, true)) {
								continue;
							}
						}
						$federatedRows[] = $item;
					}
				}
			}
			$priorTotal += $fedCounts['total'];
		}

		$mergedRows = array_merge($rawRows, $federatedRows);
		$items = $this->enrichSources($mergedRows, $scopeSiteId);

		$targetRefs = $this->registry->resolveBatch($normalizedType, [$targetId], $scopeSiteId);
		$targetRef = $targetRefs[$targetId] ?? null;

		$blocking = in_array($normalizedAction, ['delete', 'unpublish', 'disable', 'archive'], true) && $liveCount > 0;
		$severity = match (true) {
			$blocking => 'blocking',
			$totalCount > 0 && 'rename' === $normalizedAction => 'warning',
			$totalCount > 0 => 'info',
			default => 'none',
		};

		$autoRedirectEnabled = 'page' === $normalizedType && 'rename' === $normalizedAction && $this->isAutoRedirectEnabled($siteId);

		return new ImpactReport(
			targetType: $normalizedType,
			targetId: $targetId,
			action: $normalizedAction,
			siteId: $siteId,
			totalCount: $totalCount,
			liveCount: $liveCount,
			draftCount: $draftCount,
			severity: $severity,
			blocking: $blocking,
			autoRedirectEnabled: $autoRedirectEnabled,
			items: $items,
			target: $targetRef,
			limit: $boundedLimit,
			offset: $boundedOffset,
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 *
	 * @return list<array<string, mixed>>
	 */
	private function enrichSources(array $rows, ?int $scopeSiteId): array
	{
		if ([] === $rows) {
			return [];
		}

		$idsByType = [];
		foreach ($rows as $row) {
			$sType = EntityReferenceTypeAliases::normalize((string) ($row['source_type'] ?? ''));
			$sId = (string) ($row['source_id'] ?? '');
			if ('' !== $sType && '' !== $sId) {
				$idsByType[$sType][] = $sId;
			}
		}

		$resolved = [];
		foreach ($idsByType as $type => $ids) {
			$resolved[$type] = $this->registry->resolveBatch($type, array_values(array_unique($ids)), $scopeSiteId);
		}

		$items = [];
		foreach ($rows as $row) {
			$sType = EntityReferenceTypeAliases::normalize((string) ($row['source_type'] ?? ''));
			$sId = (string) ($row['source_id'] ?? '');
			$ref = $resolved[$sType][$sId] ?? null;
			$isDraft = (bool) ($row['is_draft'] ?? false);

			$items[] = [
				'sourceType' => $sType,
				'sourceId' => $sId,
				'sourceSiteId' => (int) ($row['source_site_id'] ?? $row['site_id'] ?? 0),
				'sourceLabel' => null !== $ref ? $ref->label : sprintf('%s #%s', ucfirst(str_replace('_', ' ', $sType)), $sId),
				'sourceStatus' => null !== $ref ? $ref->status : 'unknown',
				'sourceIsLive' => null !== $ref ? $ref->isLive : !$isDraft,
				'sourceSiteName' => $ref?->siteName,
				'adminUrl' => $ref?->adminUrl,
				'editorUrl' => $ref?->editorUrl,
				'relationType' => (string) ($row['relation_type'] ?? 'reference'),
				'fieldPath' => (string) ($row['field_path'] ?? ''),
				'isDraft' => $isDraft,
				'isBroken' => (bool) ($row['is_broken'] ?? false),
				'brokenReason' => isset($row['broken_reason']) ? (string) $row['broken_reason'] : null,
				'federated' => (bool) ($row['federated'] ?? false),
			];
		}

		return $items;
	}

	private function isAutoRedirectEnabled(int $siteId): bool
	{
		if ($siteId <= 0 || !$this->activationChecker->isActive('iikiti-redirects') || null === $this->siteRepository) {
			return false;
		}

		try {
			$site = $this->siteRepository->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$site instanceof Site) {
				return false;
			}
			$plugins = $site->getProperties()->get('plugins')?->getValue();
			if (!is_array($plugins)) {
				return false;
			}
			$cfg = $plugins['configuration']['iikiti-redirects'] ?? null;

			return is_array($cfg) && (bool) ($cfg['auto_create_on_page_move'] ?? true);
		} catch (\Throwable) {
			return false;
		}
	}
}
