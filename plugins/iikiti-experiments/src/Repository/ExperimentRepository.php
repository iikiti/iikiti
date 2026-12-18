<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\Experiments\Entity\Experiment;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Site-scoped repository for Experiments with per-request memoization
 * and batch-loaded variants/goals (zero N+1 queries).
 */
final class ExperimentRepository implements ResetInterface
{
	/** @var array<int, list<Experiment>> */
	private array $runningBySiteCache = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
	) {
	}

	public function findForSite(int $siteId, int $id): ?Experiment
	{
		/** @var Experiment|null $experiment */
		$experiment = $this->entityManager->createQueryBuilder()->
			select('e')->
			from(Experiment::class, 'e')->
			where('e.siteId = :siteId')->
			andWhere('e.id = :id')->
			setParameter('siteId', $siteId)->
			setParameter('id', $id)->
			getQuery()->
			getOneOrNullResult();

		return $experiment;
	}

	public function findBySlugForSite(int $siteId, string $slug): ?Experiment
	{
		/** @var Experiment|null $experiment */
		$experiment = $this->entityManager->createQueryBuilder()->
			select('e')->
			from(Experiment::class, 'e')->
			where('e.siteId = :siteId')->
			andWhere('e.slug = :slug')->
			setParameter('siteId', $siteId)->
			setParameter('slug', $slug)->
			getQuery()->
			getOneOrNullResult();

		return $experiment;
	}

	/**
	 * @return list<Experiment>
	 */
	public function findRunningForSite(int $siteId): array
	{
		if (isset($this->runningBySiteCache[$siteId])) {
			return $this->runningBySiteCache[$siteId];
		}

		/** @var list<Experiment> $experiments */
		$experiments = $this->entityManager->createQueryBuilder()->
			select('e')->
			from(Experiment::class, 'e')->
			where('e.siteId = :siteId')->
			andWhere('e.status = :status')->
			setParameter('siteId', $siteId)->
			setParameter('status', Experiment::STATUS_RUNNING)->
			orderBy('e.id', \SortDirection::Ascending)->
			getQuery()->
			getResult();

		// Batch-warm variants and goals in 2 queries instead of N+1.
		if ([] !== $experiments) {
			$ids = array_values(array_filter(array_map(static fn (Experiment $e): ?int => $e->getId(), $experiments)));
			if ([] !== $ids) {
				$this->entityManager->createQueryBuilder()->
					select('e, v')->
					from(Experiment::class, 'e')->
					leftJoin('e.variants', 'v')->
					where('e.id IN (:ids)')->
					setParameter('ids', $ids)->
					getQuery()->
					getResult();

				$this->entityManager->createQueryBuilder()->
					select('e, g')->
					from(Experiment::class, 'e')->
					leftJoin('e.goals', 'g')->
					where('e.id IN (:ids)')->
					setParameter('ids', $ids)->
					getQuery()->
					getResult();
			}
		}

		$this->runningBySiteCache[$siteId] = $experiments;

		return $experiments;
	}

	/**
	 * @return list<Experiment>
	 */
	public function listForSite(int $siteId, ?string $status = null, ?string $scope = null, ?string $search = null): array
	{
		$qb = $this->entityManager->createQueryBuilder()->
			select('e')->
			from(Experiment::class, 'e')->
			where('e.siteId = :siteId')->
			setParameter('siteId', $siteId)->
			orderBy('e.updatedAt', \SortDirection::Descending);

		if (null !== $status && '' !== $status) {
			$qb->andWhere('e.status = :status')->setParameter('status', $status);
		}
		if (null !== $scope && '' !== $scope) {
			$qb->andWhere('e.scope = :scope')->setParameter('scope', $scope);
		}
		if (null !== $search && '' !== trim($search)) {
			$qb->andWhere('(LOWER(e.name) LIKE :q OR LOWER(e.slug) LIKE :q)')->
				setParameter('q', '%'.strtolower(trim($search)).'%');
		}

		/** @var list<Experiment> $result */
		$result = $qb->getQuery()->getResult();

		if ([] !== $result) {
			$ids = array_values(array_filter(array_map(static fn (Experiment $e): ?int => $e->getId(), $result)));
			if ([] !== $ids) {
				$this->entityManager->createQueryBuilder()->
					select('e, v')->
					from(Experiment::class, 'e')->
					leftJoin('e.variants', 'v')->
					where('e.id IN (:ids)')->
					setParameter('ids', $ids)->
					getQuery()->
					getResult();

				$this->entityManager->createQueryBuilder()->
					select('e, g')->
					from(Experiment::class, 'e')->
					leftJoin('e.goals', 'g')->
					where('e.id IN (:ids)')->
					setParameter('ids', $ids)->
					getQuery()->
					getResult();
			}
		}

		return $result;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function fetchRollupsForExperiment(int $siteId, int $experimentId): array
	{
		$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = '' !== $schema ? $schema.'.experiment_daily_rollups' : 'experiment_daily_rollups';

		/** @var list<array<string, mixed>> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT variant_id, goal_id, bucket_date, consent_state, exposures, unique_exposures, conversions, unique_conversions, revenue_minor, currency_code
				FROM %s
				WHERE site_id = :siteId AND experiment_id = :experimentId
				ORDER BY bucket_date ASC, variant_id ASC',
				$table,
			),
			['siteId' => $siteId, 'experimentId' => $experimentId],
		);

		return $rows;
	}

	public function variantHasRollups(int $siteId, int $variantId): bool
	{
		$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$table = '' !== $schema ? $schema.'.experiment_daily_rollups' : 'experiment_daily_rollups';

		return 1 === (int) $this->connection->fetchOne(
			sprintf('SELECT 1 FROM %s WHERE site_id = :siteId AND variant_id = :variantId LIMIT 1', $table),
			['siteId' => $siteId, 'variantId' => $variantId],
		);
	}

	public function invalidateSiteCache(int $siteId): void
	{
		unset($this->runningBySiteCache[$siteId]);
	}

	public function reset(): void
	{
		$this->runningBySiteCache = [];
	}
}
