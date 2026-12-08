<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Release\ContentReleaseManager;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:content:releases:publish', description: 'Atomically publish an approved Coordinated Content Release.')]
final class ContentReleasePublishCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ContentReleaseManager $manager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addArgument('id', InputArgument::REQUIRED, 'Release ID')->
			addOption('as-user', null, InputOption::VALUE_REQUIRED, 'Acting user ID')->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Check conflicts without publishing');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$releaseId = (int) $input->getArgument('id');
		$userId = (int) $input->getOption('as-user');

		$release = $this->entityManager->find(ContentRelease::class, $releaseId);
		$actor = $this->entityManager->find(User::class, $userId);
		if (!$release instanceof ContentRelease || !$actor instanceof User) {
			$io->error('Release or user not found.');

			return Command::FAILURE;
		}
		$site = $this->entityManager->find(Site::class, (int) $release->getSiteId());
		if (!$site instanceof Site) {
			$io->error('Release site not found.');

			return Command::FAILURE;
		}

		if ((bool) $input->getOption('dry-run')) {
			$conflicts = $this->manager->getConflicts($releaseId, $site, $actor);
			$output->writeln((string) json_encode(['conflicts' => $conflicts], \JSON_PRETTY_PRINT));

			return [] === $conflicts ? Command::SUCCESS : Command::FAILURE;
		}

		$this->manager->applyTransition($releaseId, $site, $actor, 'publish_now');
		$io->success(sprintf('Published release #%d "%s".', $releaseId, $release->getName()));

		return Command::SUCCESS;
	}
}
