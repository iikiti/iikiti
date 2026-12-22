<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;

/**
 * @extends ObjectRepository<PopupCampaign>
 */
class PopupCampaignRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		private readonly DatabaseCacheManager $popupCacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $popupCacheManager, PopupCampaign::class);
	}

	/**
	 * Returns published, in-schedule popup campaigns for a site ordered by
	 * `popup_priority DESC, id ASC`, eager-loading `properties` to avoid N+1s
	 * and caching via `DatabaseCacheManager` generation keys.
	 *
	 * @return list<PopupCampaign>
	 */
	public function findActiveForSite(int $siteId, ?\DateTimeImmutable $now = null): array
	{
		$clock = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$qb = $this->createQueryBuilder('p', options: ['filterBySite' => false])->
			leftJoin('p.properties', 'prop')->
			addSelect('prop')->
			where('p.site = :siteId')->
			andWhere('p.isPublished = true')->
			andWhere('(p.startAt IS NULL OR p.startAt <= :now)')->
			andWhere('(p.endAt IS NULL OR p.endAt >= :now)')->
			setParameter('siteId', $siteId)->
			setParameter('now', $clock)->
			orderBy('p.priority', 'DESC')->
			addOrderBy('p.id', 'ASC');

		$query = $qb->getQuery();
		$this->popupCacheManager->decorateQuery($query, PopupCampaign::class, [
			'op' => 'findActiveForSite',
			'siteId' => $siteId,
			'minute' => $clock->format('Y-m-d H:i'),
		]);

		/** @var list<PopupCampaign> $results */
		$results = $query->getResult();

		return $results;
	}

	/**
	 * @return list<PopupCampaign>
	 */
	public function findAllForSite(int $siteId, ?string $popupType = null, ?string $purpose = null): array
	{
		$qb = $this->createQueryBuilder('p', options: ['filterBySite' => false])->
			leftJoin('p.properties', 'prop')->
			addSelect('prop')->
			where('p.site = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('p.priority', 'DESC')->
			addOrderBy('p.id', 'DESC');

		if (null !== $popupType && '' !== $popupType) {
			$qb->andWhere('p.popupType = :type')->setParameter('type', $popupType);
		}
		if (null !== $purpose && '' !== $purpose) {
			$qb->andWhere('p.purpose = :purpose')->setParameter('purpose', $purpose);
		}

		/** @var list<PopupCampaign> $results */
		$results = $qb->getQuery()->getResult();

		return $results;
	}

	public function findBySiteAndSlug(int $siteId, string $slug, bool $publishedOnly = true): ?PopupCampaign
	{
		$qb = $this->createQueryBuilder('p', options: ['filterBySite' => false])->
			leftJoin('p.properties', 'prop')->
			addSelect('prop')->
			where('p.site = :siteId')->
			andWhere('p.slug = :slug')->
			setParameter('siteId', $siteId)->
			setParameter('slug', trim($slug));

		if ($publishedOnly) {
			$qb->andWhere('p.isPublished = true');
		}

		$result = $qb->getQuery()->getOneOrNullResult();

		return $result instanceof PopupCampaign ? $result : null;
	}

	/**
	 * Batch-load published campaigns by slug in a single query (eliminates N+1 in `/evaluate`).
	 *
	 * @param list<string> $slugs
	 *
	 * @return array<string, PopupCampaign>
	 */
	public function findBySiteAndSlugs(int $siteId, array $slugs, bool $publishedOnly = true): array
	{
		$normalized = array_values(array_unique(array_filter(array_map('trim', $slugs), static fn (string $s): bool => '' !== $s)));
		if ([] === $normalized) {
			return [];
		}

		$qb = $this->createQueryBuilder('p', options: ['filterBySite' => false])->
			leftJoin('p.properties', 'prop')->
			addSelect('prop')->
			where('p.site = :siteId')->
			andWhere('p.slug IN (:slugs)')->
			setParameter('siteId', $siteId)->
			setParameter('slugs', $normalized);

		if ($publishedOnly) {
			$qb->andWhere('p.isPublished = true');
		}

		/** @var list<PopupCampaign> $rows */
		$rows = $qb->getQuery()->getResult();
		$bySlug = [];
		foreach ($rows as $row) {
			$bySlug[$row->getSlug()] = $row;
		}

		return $bySlug;
	}

	/**
	 * Atomically reserve or update a slug in `popup_campaign_slug_registry` for a site.
	 * Uses `DO UPDATE ... WHERE campaign_id = :campaignId RETURNING campaign_id` so
	 * concurrent claims for the same slug cannot both return true.
	 */
	public function claimSlug(int $siteId, int $campaignId, string $slug): bool
	{
		$conn = $this->getEntityManager()->getConnection();
		$normalized = strtolower(trim($slug));

		$ownerId = $conn->fetchOne(
			'INSERT INTO popup_campaign_slug_registry (site_id, slug, campaign_id) '.
			'VALUES (:siteId, :slug, :campaignId) '.
			'ON CONFLICT (site_id, slug) DO UPDATE '.
			'SET campaign_id = popup_campaign_slug_registry.campaign_id '.
			'WHERE popup_campaign_slug_registry.campaign_id = :campaignId '.
			'RETURNING campaign_id',
			['siteId' => $siteId, 'slug' => $normalized, 'campaignId' => $campaignId],
		);

		if (false === $ownerId || (int) $ownerId !== $campaignId) {
			return false;
		}

		$conn->executeStatement(
			'DELETE FROM popup_campaign_slug_registry WHERE campaign_id = :campaignId AND (site_id <> :siteId OR slug <> :slug)',
			['campaignId' => $campaignId, 'siteId' => $siteId, 'slug' => $normalized],
		);

		return true;
	}

	public function releaseSlug(int $campaignId): void
	{
		$this->getEntityManager()->getConnection()->executeStatement(
			'DELETE FROM popup_campaign_slug_registry WHERE campaign_id = :campaignId',
			['campaignId' => $campaignId],
		);
	}
}
