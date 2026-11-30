<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Preview\PreviewLinkManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:preview-links:create',
	description: 'Create an HMAC-signed, time-limited shareable preview link for a draft, revision, or scheduled timestamp.',
)]
final class PreviewLinksCreateCommand extends Command
{
	public function __construct(
		private readonly PreviewLinkManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addArgument('type', InputArgument::REQUIRED, 'Publishable object type')
			->addArgument('id', InputArgument::REQUIRED, 'Object ID')
			->addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks')
			->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Preview mode: draft, revision, or scheduled', 'draft')
			->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision number (when mode=revision)')
			->addOption('at', null, InputOption::VALUE_REQUIRED, 'ISO-8601 target timestamp (when mode=scheduled)')
			->addOption('ttl', null, InputOption::VALUE_REQUIRED, 'Lifetime in seconds')
			->addOption('label', null, InputOption::VALUE_REQUIRED, 'Optional reviewer label', '')
			->addOption('max-views', null, InputOption::VALUE_REQUIRED, 'Optional maximum view count')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$revision = $input->getOption('revision');
		$ttl = $input->getOption('ttl');
		$maxViews = $input->getOption('max-views');

		$link = $this->manager->create(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			$user,
			(string) $input->getOption('mode'),
			null !== $revision ? (int) $revision : null,
			is_string($at = $input->getOption('at')) && '' !== $at ? $at : null,
			null !== $ttl ? (int) $ttl : null,
			(string) $input->getOption('label'),
			null !== $maxViews ? (int) $maxViews : null,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($link, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->definitionList(
			['Token ID' => $link['tokenId']],
			['Mode' => $link['mode']],
			['Expires At' => $link['expiresAt']],
			['URL' => $link['url']],
		);

		return Command::SUCCESS;
	}
}
