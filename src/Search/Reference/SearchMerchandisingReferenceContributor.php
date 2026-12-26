<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Reference;

use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Search\Entity\SearchMerchandisingRule;
use iikiti\CMS\Search\Entity\SearchMerchandisingTarget;
use iikiti\CMS\Search\Repository\SearchMerchandisingRuleRepository;

/**
 * Contributes outgoing cross-entity dependency edges from search merchandising
 * rules (targets + banner DAM image assets) to `entity_references`.
 */
final class SearchMerchandisingReferenceContributor implements ReferenceContributorInterface
{
	public const string SOURCE_TYPE = 'search_merchandising_rule';

	public function __construct(
		private readonly SearchMerchandisingRuleRepository $ruleRepository,
	) {
	}

	public function getKey(): string
	{
		return 'core.search_merchandising';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return [self::SOURCE_TYPE];
	}

	public function getSourceEntityClasses(): array
	{
		return [
			SearchMerchandisingRule::class,
			SearchMerchandisingTarget::class,
		];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if ($entity instanceof SearchMerchandisingTarget) {
			$entity = $entity->getRule();
		}

		if (!$entity instanceof SearchMerchandisingRule) {
			return null;
		}

		$id = $entity->getId();
		if (null === $id) {
			return null;
		}

		return [
			'sourceType' => self::SOURCE_TYPE,
			'sourceId' => (string) $id,
			'siteId' => $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (self::SOURCE_TYPE !== $sourceType) {
			return [];
		}

		$rule = $entity instanceof SearchMerchandisingRule ?
			$entity :
			$this->ruleRepository->find((int) $sourceId);

		if (!$rule instanceof SearchMerchandisingRule) {
			return [];
		}

		$refs = [];
		foreach ($rule->getTargets() as $target) {
			$refs[] = new ExtractedReference(
				targetType: $target->getObjectType(),
				targetId: (string) $target->getObjectId(),
				relationType: 'search_'.$target->getAction()->value,
				fieldPath: 'targets.'.$target->getAction()->value,
			);
		}

		$banner = $rule->getBannerConfig();
		if (is_array($banner) && isset($banner['imageAssetId']) && is_numeric($banner['imageAssetId']) && (int) $banner['imageAssetId'] > 0) {
			$refs[] = new ExtractedReference(
				targetType: 'uploadeddigitalasset',
				targetId: (string) (int) $banner['imageAssetId'],
				relationType: 'search_banner_image',
				fieldPath: 'bannerConfig.imageAssetId',
			);
		}

		return $refs;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$criteria = null !== $siteId ? ['siteId' => $siteId] : [];
		$rules = $this->ruleRepository->findBy($criteria, ['id' => 'ASC']);

		foreach ($rules as $rule) {
			$id = $rule->getId();
			if (null === $id) {
				continue;
			}
			yield [
				'sourceType' => self::SOURCE_TYPE,
				'sourceId' => (string) $id,
				'siteId' => $rule->getSiteId(),
			];
		}
	}
}
