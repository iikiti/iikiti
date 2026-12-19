<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Command;

use iikiti\Extension\Events\Repository\EventRepository;
use iikiti\Extension\Events\Service\OccurrenceSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:events:sync-occurrences', description: 'Re-expands recurring RFC 5545 occurrences for events.')]
final class SyncOccurrencesCommand extends Command
{
	public function __construct(
		private readonly EventRepository $eventRepository,
		private readonly OccurrenceSyncService $syncService,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site-id', null, InputOption::VALUE_REQUIRED, 'Optional site ID to filter events.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteIdOpt = $input->getOption('site-id');
		$criteria = [];
		if (null !== $siteIdOpt && '' !== (string) $siteIdOpt) {
			$criteria['site'] = (int) $siteIdOpt;
		}

		$events = $this->eventRepository->findBy($criteria);
		$total = 0;
		foreach ($events as $event) {
			$total += $this->syncService->syncForEvent($event);
		}

		$output->writeln(sprintf('Synced %d occurrences across %d event(s).', $total, count($events)));

		return Command::SUCCESS;
	}
}
