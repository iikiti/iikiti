<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:content:releases:list', description: 'List Coordinated Content Releases for a site.')]
final class ContentReleaseListCommand extends Command
{
	public function __construct(
		private readonly ContentReleaseRepository $releases,
		private readonly ContentReleaseItemRepository $items,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID')->
			addOption('status', null, InputOption::VALUE_OPTIONAL, 'Filter by status')->
			addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Maximum rows', 50)->
			addOption('json', null, InputOption::VALUE_NONE, 'Output JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$siteId = (int) $input->getOption('site');
		if ($siteId <= 0) {
			new SymfonyStyle($input, $output)->error('--site=<siteId> is required.');

			return Command::FAILURE;
		}
		$status = is_string($input->getOption('status')) ? $input->getOption('status') : null;
		$limit = (int) $input->getOption('limit');

		$rows = $this->releases->findForSite($siteId, $status, $limit, 0);
		$counts = $this->items->countByReleaseIds(array_map(static fn ($r): int => (int) $r->getId(), $rows));

		$data = [];
		foreach ($rows as $r) {
			$id = (int) $r->getId();
			$data[] = [
				'id' => $id,
				'name' => $r->getName(),
				'status' => $r->getReleaseStatus(),
				'items' => $counts[$id] ?? 0,
				'scheduledAt' => $r->getReleaseScheduledAt()?->format(\DateTimeInterface::ATOM),
				'publishedAt' => $r->getReleasePublishedAt()?->format(\DateTimeInterface::ATOM),
			];
		}

		if ((bool) $input->getOption('json')) {
			$output->writeln((string) json_encode(['items' => $data, 'total' => count($data)], \JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		$io = new SymfonyStyle($input, $output);
		$io->table(['ID', 'Name', 'Status', 'Items', 'Scheduled', 'Published'], array_map(
			static fn (array $row): array => [$row['id'], $row['name'], $row['status'], $row['items'], $row['scheduledAt'] ?? '-', $row['publishedAt'] ?? '-'],
			$data,
		));

		return Command::SUCCESS;
	}
}
