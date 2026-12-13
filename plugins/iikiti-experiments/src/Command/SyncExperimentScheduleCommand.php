<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Command;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\Service\ExperimentLifecycleService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'iikiti:experiments:sync-schedule',
	description: 'Activate scheduled experiments, complete expired running experiments, and prune expired deduplication keys.',
)]
final class SyncExperimentScheduleCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly ExperimentLifecycleService $lifecycleService,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$started = 0;
		$completed = 0;

		/** @var list<Experiment> $dueToStart */
		$dueToStart = $this->entityManager->createQueryBuilder()
			->select('e')
			->from(Experiment::class, 'e')
			->where('e.status = :status')
			->andWhere('e.startAt IS NOT NULL AND e.startAt <= :now')
			->setParameter('status', Experiment::STATUS_SCHEDULED)
			->setParameter('now', $now)
			->getQuery()
			->getResult();

		foreach ($dueToStart as $experiment) {
			try {
				$this->lifecycleService->transition($experiment, Experiment::STATUS_RUNNING, 'system');
				++$started;
			} catch (\DomainException) {
				// Skip invalid scheduled experiments without aborting batch.
			}
		}

		/** @var list<Experiment> $dueToComplete */
		$dueToComplete = $this->entityManager->createQueryBuilder()
			->select('e')
			->from(Experiment::class, 'e')
			->where('e.status = :status')
			->andWhere('e.endAt IS NOT NULL AND e.endAt <= :now')
			->setParameter('status', Experiment::STATUS_RUNNING)
			->setParameter('now', $now)
			->getQuery()
			->getResult();

		foreach ($dueToComplete as $experiment) {
			try {
				$this->lifecycleService->transition($experiment, Experiment::STATUS_COMPLETED, 'system');
				++$completed;
			} catch (\DomainException) {
				// Skip invalid transitions without aborting batch.
			}
		}

		$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$dedupTable = '' !== $schema ? $schema.'.experiment_event_dedup' : 'experiment_event_dedup';
		$pruned = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE dedup_key IN (SELECT dedup_key FROM %s WHERE expires_at < NOW() LIMIT 10000)', $dedupTable, $dedupTable),
		);

		$output->writeln(sprintf('Started: %d, Completed: %d, Pruned dedup keys: %d', $started, $completed, $pruned));

		return Command::SUCCESS;
	}
}
