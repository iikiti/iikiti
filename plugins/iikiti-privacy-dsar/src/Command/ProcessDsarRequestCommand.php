<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Command;

use iikiti\Extension\PrivacyDsar\Service\DsarOrchestrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:privacy:dsar:process',
	description: 'Process a verified/approved DSAR request synchronously by UUID.',
)]
final class ProcessDsarRequestCommand extends Command
{
	public function __construct(
		private readonly DsarOrchestrator $orchestrator,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addArgument('uuid', InputArgument::REQUIRED, 'DSAR request UUID');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$uuid = (string) $input->getArgument('uuid');
		$request = $this->orchestrator->execute($uuid);

		$io->success(sprintf(
			'DSAR request %s finished with status "%s" (proof: %s).',
			$request->getRequestUuid(),
			$request->getStatus(),
			$request->getProofHash() ?? 'none',
		));

		return Command::SUCCESS;
	}
}
