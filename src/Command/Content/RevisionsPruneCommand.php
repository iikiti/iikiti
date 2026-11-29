<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use iikiti\CMS\Repository\ContentRevisionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
	name: 'iikiti:content:revisions:prune',
	description: 'Prune old autosave revisions (publish, restore, replace and checkpoint revisions are never pruned).',
)]
final class RevisionsPruneCommand extends Command
{
	public function __construct(
		private readonly ContentRevisionRepository $revisions,
		#[Autowire('%content_revisions_autosave_retention_days%')]
		private readonly ?int $defaultRetentionDays = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Age cutoff (e.g. 90d, 24h)')
			->addOption('site', null, InputOption::VALUE_REQUIRED, 'Optional site ID filter')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count matching autosave rows without deleting');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$olderThanOpt = $input->getOption('older-than');
		if (is_string($olderThanOpt) && '' !== $olderThanOpt) {
			$cutoff = ContentRevisionCommandSupport::parseOlderThan($olderThanOpt);
		} elseif (null !== $this->defaultRetentionDays && $this->defaultRetentionDays > 0) {
			$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $this->defaultRetentionDays));
		} else {
			$io->note('No --older-than provided and autosave retention is disabled (keep forever). Nothing to prune.');

			return Command::SUCCESS;
		}

		$siteOpt = $input->getOption('site');
		$siteId = is_string($siteOpt) && '' !== $siteOpt ? (int) $siteOpt : null;
		$dryRun = (bool) $input->getOption('dry-run');

		$count = $this->revisions->pruneAutosaves($cutoff, $siteId, $dryRun);
		$io->success(sprintf('%s %d autosave revision(s) older than %s UTC.', $dryRun ? 'Would prune' : 'Pruned', $count, $cutoff->format('Y-m-d H:i:s')));

		return Command::SUCCESS;
	}
}
