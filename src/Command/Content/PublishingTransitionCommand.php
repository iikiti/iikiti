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
	name: 'iikiti:content:publishing:transition',
	description: 'Apply an editorial publishing workflow transition to a DbObject or site_home.',
)]
final class PublishingTransitionCommand extends Command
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
			->addArgument('type', InputArgument::REQUIRED, 'Publishable object type')
			->addArgument('id', InputArgument::REQUIRED, 'Object ID')
			->addArgument('transition', InputArgument::REQUIRED, 'Workflow transition name')
			->addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks')
			->addOption('comment', null, InputOption::VALUE_REQUIRED, 'Optional editorial note/comment')
			->addOption('publish-at', null, InputOption::VALUE_REQUIRED, 'ISO-8601 publish_at timestamp (for schedule)')
			->addOption('unpublish-at', null, InputOption::VALUE_REQUIRED, 'Optional ISO-8601 unpublish_at timestamp')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output raw JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$payload = [];
		if (is_string($comment = $input->getOption('comment')) && '' !== $comment) {
			$payload['comment'] = $comment;
		}
		if (is_string($publishAt = $input->getOption('publish-at')) && '' !== $publishAt) {
			$payload['publish_at'] = $publishAt;
		}
		if (is_string($unpublishAt = $input->getOption('unpublish-at')) && '' !== $unpublishAt) {
			$payload['unpublish_at'] = $unpublishAt;
		}

		$status = $this->manager->applyTransition(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			(string) $input->getArgument('transition'),
			$payload,
			$user,
		);

		if (true === $input->getOption('json')) {
			$output->writeln(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->success(sprintf(
			'%s#%d transitioned to "%s" (live: %s).',
			$status['objectType'],
			$status['objectId'],
			$status['lifecycleState'],
			true === $status['isLive'] ? 'yes' : 'no',
		));

		return Command::SUCCESS;
	}
}
