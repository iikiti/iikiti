<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewLinkManager;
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

#[AsCommand(name: 'iikiti:content:releases:preview-link', description: 'Generate a shareable site-wide preview link for a Coordinated Content Release.')]
final class ContentReleasePreviewLinkCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ReleasePreviewLinkManager $previewLinks,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addArgument('id', InputArgument::REQUIRED, 'Release ID')->
			addOption('as-user', null, InputOption::VALUE_REQUIRED, 'Acting user ID')->
			addOption('label', null, InputOption::VALUE_OPTIONAL, 'Preview link label', 'CLI preview')->
			addOption('ttl', null, InputOption::VALUE_OPTIONAL, 'TTL in seconds', 86400)->
			addOption('max-views', null, InputOption::VALUE_OPTIONAL, 'Optional max views')->
			addOption('path', null, InputOption::VALUE_OPTIONAL, 'Entry path', '/');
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

		$rawMax = $input->getOption('max-views');
		$link = $this->previewLinks->createLink(
			$releaseId,
			$site,
			$actor,
			(string) $input->getOption('label'),
			(int) $input->getOption('ttl'),
			is_numeric($rawMax) ? (int) $rawMax : null,
			(string) $input->getOption('path'),
		);

		$io->success(sprintf('Preview URL: %s', (string) ($link['url'] ?? '')));

		return Command::SUCCESS;
	}
}
