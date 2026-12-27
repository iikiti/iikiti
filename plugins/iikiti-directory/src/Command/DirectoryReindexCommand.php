<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\Directory\Repository\DirectoryDefinitionRepository;
use iikiti\Extension\Directory\Service\DirectoryIndexSynchronizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:directory:reindex', description: 'Rebuild the denormalized directory_entry_index table for configured directories.')]
final class DirectoryReindexCommand extends Command
{
	public function __construct(
		private readonly DirectoryDefinitionRepository $directories,
		private readonly DirectoryIndexSynchronizer $synchronizer,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Restrict reindex to a single site ID.');
		$this->addOption('directory', null, InputOption::VALUE_OPTIONAL, 'Restrict reindex to a single directory slug.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteOpt = $input->getOption('site');
		$dirOpt = $input->getOption('directory');
		$criteria = [];
		if (null !== $siteOpt && is_numeric($siteOpt)) {
			$criteria['siteId'] = (int) $siteOpt;
		}
		if (is_string($dirOpt) && '' !== trim($dirOpt)) {
			$criteria['slug'] = strtolower(trim($dirOpt));
		}

		$defs = $this->directories->findBy($criteria);
		$total = 0;
		$seen = [];
		foreach ($defs as $def) {
			$key = $def->getSiteId().':'.$def->getContentTypeSlug();
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$count = $this->synchronizer->reindexContentType($def->getSiteId(), $def->getContentTypeSlug());
			$total += $count;
			$this->audit->record(
				sprintf('Reindexed %d directory entries for site %d type %s', $count, $def->getSiteId(), $def->getContentTypeSlug()),
				'directory_reindexed',
				'directory_entry_index',
				$def->getId(),
				details: ['contentTypeSlug' => $def->getContentTypeSlug(), 'count' => $count],
				siteId: $def->getSiteId(),
				actorType: 'system',
			);
			$output->writeln(sprintf('Site %d / %s: indexed %d entries.', $def->getSiteId(), $def->getContentTypeSlug(), $count));
		}

		$output->writeln(sprintf('Done. Total indexed: %d entries.', $total));

		return Command::SUCCESS;
	}
}
