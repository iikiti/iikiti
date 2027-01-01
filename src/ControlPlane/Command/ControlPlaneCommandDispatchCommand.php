<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Command;

use iikiti\CMS\ControlPlane\Transport\ControlPlaneCommandDispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:control-plane:dispatch-commands',
	description: 'Dispatch pending Control Plane commands to enrolled Remote Site Runtimes.',
)]
final class ControlPlaneCommandDispatchCommand extends Command
{
	public function __construct(
		private readonly ControlPlaneCommandDispatcher $dispatcher,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum commands to claim per run.', '50');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$stats = $this->dispatcher->dispatchDue((int) $input->getOption('limit'));
		$io->success(sprintf(
			'Dispatched %d command(s): %d acked, %d retried, %d failed.',
			$stats['claimed'],
			$stats['acked'],
			$stats['retried'],
			$stats['failed'],
		));

		return Command::SUCCESS;
	}
}
