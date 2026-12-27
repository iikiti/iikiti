<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Command;

use iikiti\Extension\Sync\Service\SyncConflictManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:sync:conflicts:list',
	description: 'List open quarantined sync conflicts.',
)]
final class SyncConflictsListCommand extends Command
{
	public function __construct(
		private readonly SyncConflictManager $conflicts,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('policy', null, InputOption::VALUE_REQUIRED, 'Filter by sync policy ID.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$policyOpt = $input->getOption('policy');
		$policyId = is_string($policyOpt) && ctype_digit($policyOpt) ? (int) $policyOpt : null;

		$rows = $this->conflicts->listOpen($policyId);
		if ([] === $rows) {
			$io->success('No open sync conflicts.');

			return Command::SUCCESS;
		}
		$io->table(
			['ID', 'Policy', 'Kind', 'Type', 'Key', 'Site'],
			array_map(static fn (array $r): array => [(string) $r['id'], (string) $r['policy_id'], (string) $r['conflict_kind'], (string) $r['type'], (string) $r['item_key'], (string) $r['site_key']], $rows),
		);

		return Command::SUCCESS;
	}
}
