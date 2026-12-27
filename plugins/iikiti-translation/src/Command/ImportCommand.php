<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Translation\Service\TranslationExchangeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:translation:import', description: 'Import XLIFF 2.1 or JSON translations into draft storage (dry-run by default).')]
final class ImportCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PluginActivationChecker $activationChecker,
		private readonly TranslationExchangeService $exchange,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID.')->
			addOption('file', null, InputOption::VALUE_REQUIRED, 'Path to XLIFF 2.1 or JSON file.')->
			addOption('format', null, InputOption::VALUE_OPTIONAL, 'Format: xliff21 or json.', 'xliff21')->
			addOption('as-user', null, InputOption::VALUE_REQUIRED, 'Actor user ID.')->
			addOption('apply', null, InputOption::VALUE_NONE, 'Apply changes to draft storage (default is dry-run).')->
			addOption('submit-for-review', null, InputOption::VALUE_NONE, 'Submit imported targets for editorial review.');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) ($input->getOption('site') ?? 0);
		$file = (string) ($input->getOption('file') ?? '');
		$userId = (int) ($input->getOption('as-user') ?? 0);
		if ($siteId <= 0 || '' === $file || !is_readable($file) || $userId <= 0) {
			$output->writeln('<error>Valid --site, readable --file, and --as-user are required.</error>');

			return Command::FAILURE;
		}
		$site = $this->entityManager->find(Site::class, $siteId);
		$user = $this->entityManager->find(User::class, $userId);
		if (!$site instanceof Site || !$user instanceof User || !$this->activationChecker->isActiveForSite('iikiti-translation', $site)) {
			$output->writeln('<error>Site/user not found or iikiti-translation is inactive.</error>');

			return Command::FAILURE;
		}

		$content = file_get_contents($file);
		if (false === $content) {
			$output->writeln('<error>Failed to read input file.</error>');

			return Command::FAILURE;
		}

		$result = $this->exchange->import(
			$site,
			$content,
			(string) ($input->getOption('format') ?? 'xliff21'),
			$user,
			dryRun: true !== $input->getOption('apply'),
			submitForReview: true === $input->getOption('submit-for-review'),
			actorType: 'system',
		);

		$output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

		return Command::SUCCESS;
	}
}
