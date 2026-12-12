<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\ObjectPartitionMaintenance;

/**
 * Inspects PostgreSQL site/quarter partition coverage for `objects` and `content_revisions`
 * across site 0 and all persisted sites for the current and next 3 quarters.
 */
final readonly class PartitionCoverageInspector
{
	private const int QUARTERS_AHEAD = 4;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private SiteRepository $sites,
		private ObjectPartitionMaintenance $partitionMaintenance,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @return array{
	 *     supported:bool,
	 *     status:string,
	 *     quarters:list<string>,
	 *     expectedCount:int,
	 *     presentCount:int,
	 *     missingCount:int,
	 *     missing:list<array{table:string,siteId:string,siteDomain:string,quarter:string,partitionName:string,severity:string}>
	 * }
	 */
	public function inspect(?\DateTimeImmutable $now = null): array
	{
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$quarterStart = self::quarterStart($now);
		$quarterLabels = [];
		$quarterDates = [];
		for ($offset = 0; $offset < self::QUARTERS_AHEAD; ++$offset) {
			$dt = $quarterStart->modify(sprintf('+%d months', 3 * $offset));
			$year = (int) $dt->format('Y');
			$q = intdiv((int) $dt->format('n') - 1, 3) + 1;
			$quarterLabels[] = sprintf('%04d-Q%d', $year, $q);
			$quarterDates[] = ['year' => $year, 'quarter' => $q, 'label' => sprintf('%04d-Q%d', $year, $q), 'offset' => $offset];
		}

		if (!$this->isPartitionedSchema()) {
			return [
				'supported' => false,
				'status' => 'unsupported',
				'quarters' => $quarterLabels,
				'expectedCount' => 0,
				'presentCount' => 0,
				'missingCount' => 0,
				'missing' => [],
			];
		}

		$siteDomains = ['0' => '(global)'];
		foreach ($this->sites->findAllWithProperties() as $site) {
			if (null !== $site->getId()) {
				$sid = SitePartitionManager::normalizeSiteId($site->getId());
				$rawDomain = $site->getProperties()->get('domain')?->getValue();
				$siteDomains[$sid] = \is_string($rawDomain) && '' !== $rawDomain ? $rawDomain : '#'.$sid;
			}
		}

		$existing = $this->fetchExistingPartitionNames();
		$missing = [];
		$expectedCount = 0;

		foreach (SitePartitionManager::ROOT_TABLES as $rootTable) {
			foreach ($siteDomains as $siteId => $domain) {
				foreach ($quarterDates as $qInfo) {
					++$expectedCount;
					$partitionName = sprintf('%s_site_%s_%04d_q%d', $rootTable, $siteId, $qInfo['year'], $qInfo['quarter']);
					if (!isset($existing[$partitionName])) {
						$severity = match ($qInfo['offset']) {
							0 => OpsHealthAlert::SEVERITY_CRITICAL,
							1 => OpsHealthAlert::SEVERITY_WARNING,
							default => OpsHealthAlert::SEVERITY_INFO,
						};
						$missing[] = [
							'table' => $rootTable,
							'siteId' => sprintf('%s', $siteId),
							'siteDomain' => $domain,
							'quarter' => $qInfo['label'],
							'partitionName' => $partitionName,
							'severity' => $severity,
						];
					}
				}
			}
		}

		$missingCount = count($missing);
		$status = 'ok';
		foreach ($missing as $item) {
			if (OpsHealthAlert::SEVERITY_CRITICAL === $item['severity']) {
				$status = 'critical';
				break;
			}
			if (OpsHealthAlert::SEVERITY_WARNING === $item['severity']) {
				$status = 'warning';
			} elseif ('ok' === $status) {
				$status = 'info';
			}
		}

		return [
			'supported' => true,
			'status' => $status,
			'quarters' => $quarterLabels,
			'expectedCount' => $expectedCount,
			'presentCount' => $expectedCount - $missingCount,
			'missingCount' => $missingCount,
			'missing' => $missing,
		];
	}

	public function ensureUpcoming(): int
	{
		$ensured = $this->partitionMaintenance->ensureUpcoming();
		$this->auditRecorder?->record(
			sprintf('Ensured upcoming quarterly partitions (%d combinations)', $ensured),
			'partitions_ensured',
			'database_partition',
			details: ['ensured_combinations' => $ensured],
			siteId: 0,
		);

		return $ensured;
	}

	private function isPartitionedSchema(): bool
	{
		try {
			$schema = $this->resolveSchemaName();
			$relkind = $this->connection->fetchOne(
				'SELECT c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = :schema AND c.relname = :table',
				['schema' => $schema, 'table' => 'objects'],
			);

			return 'p' === $relkind;
		} catch (\Throwable) {
			return false;
		}
	}

	/** @return array<string,true> */
	private function fetchExistingPartitionNames(): array
	{
		$schema = $this->resolveSchemaName();
		$likes = [];
		foreach (SitePartitionManager::ROOT_TABLES as $rootTable) {
			$likes[] = sprintf("child.relname LIKE '%s_site_%%'", $rootTable);
		}
		$likeClause = implode(' OR ', $likes);
		$rows = $this->connection->fetchFirstColumn(
			sprintf(
				'SELECT child.relname FROM pg_inherits inh JOIN pg_class child ON child.oid = inh.inhrelid JOIN pg_namespace ns ON ns.oid = child.relnamespace WHERE ns.nspname = :schema AND (%s)',
				$likeClause,
			),
			['schema' => $schema],
		);

		$map = [];
		foreach ($rows as $name) {
			if (\is_string($name)) {
				$map[$name] = true;
			}
		}

		return $map;
	}

	private function resolveSchemaName(): string
	{
		$resolved = $this->tableNames->resolve('objects');
		if (str_contains($resolved, '.')) {
			$parts = explode('.', $resolved, 2);

			return trim($parts[0], '"');
		}

		$current = $this->connection->fetchOne('SELECT current_schema()');

		return \is_string($current) && '' !== $current ? $current : 'public';
	}

	private static function quarterStart(\DateTimeImmutable $date): \DateTimeImmutable
	{
		$month = intdiv((int) $date->format('n') - 1, 3) * 3 + 1;

		return $date->setDate((int) $date->format('Y'), $month, 1)->setTime(0, 0);
	}
}
