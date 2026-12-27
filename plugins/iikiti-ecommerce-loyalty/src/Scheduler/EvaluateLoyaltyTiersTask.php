<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Scheduler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Daily VIP tier re-evaluation sweep for grace-period expirations and rolling-window roll-offs.
 */
#[AsCronTask('0 3 * * *', jitter: 120)]
final readonly class EvaluateLoyaltyTiersTask
{
	public function __construct(
		private Connection $connection,
		private LoyaltyTierEvaluatorService $tierEvaluator,
		private DatabaseTableNameResolver $tableNames,
		private ?EntityManagerInterface $entityManager = null,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function __invoke(): void
	{
		$this->runForDate(new \DateTimeImmutable());
	}

	public function runForDate(\DateTimeImmutable $now): int
	{
		/** @var list<array{site_id: int|string, user_id: int|string}> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT site_id, user_id
				FROM %s
				WHERE (tier_grace_until IS NOT NULL AND tier_grace_until <= :now)
					OR (current_tier_id IS NOT NULL AND updated_at <= :stale)
				ORDER BY tier_grace_until ASC NULLS LAST, updated_at ASC, id ASC
				LIMIT 200',
				$this->tableNames->resolve('ecommerce_loyalty_accounts'),
			),
			[
				'now' => $now->format(\DateTimeInterface::ATOM),
				'stale' => $now->modify('-1 day')->format(\DateTimeInterface::ATOM),
			],
		);

		$evaluated = 0;
		$siteActiveCache = [];
		foreach ($rows as $row) {
			$siteId = (int) $row['site_id'];
			if (null !== $this->activationChecker && null !== $this->entityManager) {
				if (!array_key_exists($siteId, $siteActiveCache)) {
					$site = $this->entityManager->find(Site::class, $siteId);
					$siteActiveCache[$siteId] = $site instanceof Site && $this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site);
				}
				if (!$siteActiveCache[$siteId]) {
					continue;
				}
			}

			$this->tierEvaluator->evaluateAndSync(
				siteId: $siteId,
				userId: (int) $row['user_id'],
				actorType: 'system',
				now: $now,
			);
			++$evaluated;
		}

		return $evaluated;
	}
}
