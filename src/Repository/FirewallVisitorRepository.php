<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\FirewallVisitor;

/**
 * @extends ServiceEntityRepository<FirewallVisitor>
 */
class FirewallVisitorRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
	) {
		parent::__construct($registry, FirewallVisitor::class);
	}

	/**
	 * Atomically inserts or updates a visitor row for (site_id, ip_address).
	 *
	 * @param list<string>|null $ipChain
	 */
	public function recordVisit(
		int $siteId,
		string $ipAddress,
		?array $ipChain,
		string $method,
		string $path,
		string $action,
		int $hitDelta = 1,
		?string $initialHostnameStatus = null,
		?\DateTimeImmutable $seenAt = null,
	): void {
		$now = ($seenAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
		$delta = max(1, $hitDelta);
		$status = $initialHostnameStatus ?? FirewallVisitor::STATUS_PENDING;
		$chainJson = null !== $ipChain && [] !== $ipChain ? json_encode($ipChain, JSON_THROW_ON_ERROR) : null;
		$safeMethod = substr($method, 0, 16);
		$cleanPath = preg_replace('/[\x00-\x1F\x7F]/u', '', $path) ?? '';
		$safePath = mb_strcut($cleanPath, 0, 512, 'UTF-8');
		$safeAction = substr($action, 0, 16);
		$table = $this->resolveTableName();

		$sql = sprintf(
			'INSERT INTO %s (site_id, ip_address, ip_chain, hostname_status, hostname_verified, first_seen_at, last_seen_at, hit_count, last_path, last_method, last_action)
			 VALUES (:site_id, :ip_address, :ip_chain, :hostname_status, FALSE, :now, :now, :delta, :last_path, :last_method, :last_action)
			 ON CONFLICT (site_id, ip_address) DO UPDATE SET
			     ip_chain = COALESCE(EXCLUDED.ip_chain, %s.ip_chain),
			     last_seen_at = EXCLUDED.last_seen_at,
			     hit_count = %s.hit_count + EXCLUDED.hit_count,
			     last_path = EXCLUDED.last_path,
			     last_method = EXCLUDED.last_method,
			     last_action = EXCLUDED.last_action',
			$table,
			$table,
			$table,
		);

		$this->getEntityManager()->getConnection()->executeStatement(
			$sql,
			[
				'site_id' => $siteId,
				'ip_address' => $ipAddress,
				'ip_chain' => $chainJson,
				'hostname_status' => $status,
				'now' => $now,
				'delta' => $delta,
				'last_path' => $safePath,
				'last_method' => $safeMethod,
				'last_action' => $safeAction,
			],
			[
				'site_id' => ParameterType::INTEGER,
				'delta' => ParameterType::INTEGER,
			],
		);
	}

	/**
	 * Updates reverse-DNS resolution metadata across all site rows for the given canonical IP.
	 */
	public function updateHostnameResolution(
		string $ipAddress,
		?string $hostname,
		bool $verified,
		string $status,
		\DateTimeImmutable $resolvedAt,
	): int {
		$table = $this->resolveTableName();
		$sql = sprintf(
			'UPDATE %s
			 SET hostname = :hostname,
			     hostname_verified = :verified,
			     hostname_status = :status,
			     hostname_resolved_at = :resolved_at
			 WHERE ip_address = :ip_address',
			$table,
		);

		return (int) $this->getEntityManager()->getConnection()->executeStatement(
			$sql,
			[
				'hostname' => null !== $hostname ? substr($hostname, 0, 255) : null,
				'verified' => $verified,
				'status' => substr($status, 0, 16),
				'resolved_at' => $resolvedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
				'ip_address' => $ipAddress,
			],
			[
				'verified' => ParameterType::BOOLEAN,
			],
		);
	}

	/**
	 * @param list<array{field: string, column: string, direction: 'ASC'|'DESC'}> $sorts
	 *
	 * @return array{items: list<FirewallVisitor>, total: int}
	 */
	public function findPaginated(
		?int $siteId,
		int $page,
		int $itemsPerPage,
		array $sorts,
		?string $search = null,
		?string $status = null,
	): array {
		$qb = $this->createQueryBuilder('v');
		$countQb = $this->createQueryBuilder('v')->select('COUNT(v.id)');

		foreach ([$qb, $countQb] as $builder) {
			if (null !== $siteId) {
				$builder->andWhere('v.siteId = :siteId')->setParameter('siteId', $siteId);
			}
			if (null !== $status && '' !== trim($status)) {
				$builder->andWhere('v.hostnameStatus = :status')->setParameter('status', trim($status));
			}
			if (null !== $search && '' !== trim($search)) {
				$bounded = mb_substr(trim($search), 0, 255, 'UTF-8');
				$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($bounded));
				$pattern = '%'.$escaped.'%';
				$builder->
					andWhere('(LOWER(v.ipAddress) LIKE :search OR LOWER(COALESCE(v.hostname, \'\')) LIKE :search)')->
					setParameter('search', $pattern);
			}
		}

		foreach ($sorts as $idx => $sort) {
			$direction = 'DESC' === $sort['direction'] ? \SortDirection::Descending : \SortDirection::Ascending;
			if (0 === $idx) {
				$qb->orderBy($sort['column'], $direction);
			} else {
				$qb->addOrderBy($sort['column'], $direction);
			}
		}

		$offset = (max(1, $page) - 1) * max(1, $itemsPerPage);
		$qb->setFirstResult($offset)->setMaxResults(max(1, $itemsPerPage));

		/** @var list<FirewallVisitor> $items */
		$items = $qb->getQuery()->getResult();
		$total = (int) $countQb->getQuery()->getSingleScalarResult();

		return ['items' => $items, 'total' => $total];
	}

	public function deleteOlderThan(\DateTimeImmutable $cutoff, ?int $siteId = null): int
	{
		$table = $this->resolveTableName();
		$where = 'last_seen_at < :cutoff';
		$params = ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
		if (null !== $siteId && $siteId >= 0) {
			$where .= ' AND site_id = :site_id';
			$params['site_id'] = $siteId;
		}

		return (int) $this->getEntityManager()->getConnection()->executeStatement(
			sprintf('DELETE FROM %s WHERE %s', $table, $where),
			$params,
		);
	}

	private function resolveTableName(): string
	{
		return $this->tableNames?->resolve('firewall_visitors') ?? 'firewall_visitors';
	}
}
