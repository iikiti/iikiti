<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Command;

use iikiti\Extension\Importers\Driver\ImporterDriverRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:import:drivers',
	description: 'List registered CMS migration importer drivers.',
)]
final class ImportDriversCommand extends Command
{
	public function __construct(
		private readonly ImporterDriverRegistry $drivers,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$rows = [];
		foreach ($this->drivers->all() as $driver) {
			$rows[] = [
				$driver->getKey(),
				$driver->getLabel(),
				implode(', ', $driver->getSupportedInputModes()),
				implode(', ', $driver->getAcceptedExtensions()),
			];
		}

		$io->table(['Key', 'Label', 'Input Modes', 'Extensions'], $rows);

		return Command::SUCCESS;
	}
}
