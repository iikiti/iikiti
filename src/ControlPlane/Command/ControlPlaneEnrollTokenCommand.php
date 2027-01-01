<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Command;

use iikiti\CMS\ControlPlane\Enrollment\EnrollmentService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generates a single-use enrollment token for binding a Remote Site Runtime.
 */
#[AsCommand(
	name: 'iikiti:control-plane:enroll-token',
	description: 'Create a single-use enrollment token for a Remote Site Runtime.',
)]
final class ControlPlaneEnrollTokenCommand extends Command
{
	public function __construct(
		private readonly EnrollmentService $enrollmentService,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('siteId', InputArgument::REQUIRED, 'Control Plane Site ID to bind the runtime to.')->
			addOption('ttl', null, InputOption::VALUE_REQUIRED, 'Token TTL in seconds (60-3600).', '900');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteId = (int) $input->getArgument('siteId');
		$ttl = (int) $input->getOption('ttl');

		$result = $this->enrollmentService->createEnrollmentToken($siteId, null, $ttl);

		$io->success('Enrollment token generated (treat as secret; single use only).');
		$io->definitionList(
			['Site UUID' => $result['siteUuid']],
			['Expires At' => $result['expiresAt']],
			['Enrollment Token' => $result['token']],
		);

		return Command::SUCCESS;
	}
}
