<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\WebPush\Entity\WebPushCampaign;

/**
 * @extends ServiceEntityRepository<WebPushCampaign>
 */
class WebPushCampaignRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, WebPushCampaign::class);
	}

	/** @return list<WebPushCampaign> */
	public function findForSite(int $siteId, int $limit = 50): array
	{
		/** @var list<WebPushCampaign> $campaigns */
		$campaigns = $this->findBy(
			['siteId' => $siteId],
			['id' => 'DESC'],
			max(1, min(200, $limit)),
		);

		return $campaigns;
	}
}
