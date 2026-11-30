<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:publishing:status',
	description: 'Inspect editorial publishing workflow status for a DbObject or site_home.',
)]
final class PublishingStatusCommand extends Command
{
	public function __construct(
		private readonly ContentPublishingManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addArgument('type', InputArgument::REQUIRED, 'Publishable object type (e.g. page, template, shell, lexeme, site_home)')
			->addArgument('id', InputArgument::REQUIRED, 'Object ID (or site ID for site_home)')
			->addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$status = $this->manager->getStatus(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			$user,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->definitionList(
			['Target' => $status['objectType'].'#'.$status['objectId']],
			['Lifecycle State' => (string) $status['lifecycleState']],
			['Live' => true === $status['isLive'] ? 'yes' : 'no'],
			['Workflow' => (string) ($status['workflow']['key'] ?? 'none')],
			['Publish At' => (string) ($status['publishAt'] ?? '—')],
			['Unpublish At' => (string) ($status['unpublishAt'] ?? '—')],
			['Enabled Transitions' => implode(', ', [] !== $status['enabledTransitions'] ? $status['enabledTransitions'] : ['none'])],
		);

		return Command::SUCCESS;
	}
}
