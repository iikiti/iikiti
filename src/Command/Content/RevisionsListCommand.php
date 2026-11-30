<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionManager;
use iikiti\CMS\Content\Revision\RevisionState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:revisions:list',
	description: 'List revision metadata for a template, object, or site_home target.',
)]
final class RevisionsListCommand extends Command
{
	public function __construct(
		private readonly RevisionManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addArgument('type', InputArgument::REQUIRED, 'Target type (template, object, site_home)')->
			addArgument('id', InputArgument::REQUIRED, 'Target ID')->
			addOption('kind', null, InputOption::VALUE_REQUIRED, 'Filter by kind')->
			addOption('state', null, InputOption::VALUE_REQUIRED, 'Filter by state (draft|published)')->
			addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum rows', '20')->
			addOption('as-user', null, InputOption::VALUE_REQUIRED, 'User ID for permission checks');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$kindRaw = $input->getOption('kind');
		$stateRaw = $input->getOption('state');
		$kind = is_string($kindRaw) && '' !== $kindRaw ? RevisionKind::from($kindRaw) : null;
		$state = is_string($stateRaw) && '' !== $stateRaw ? RevisionState::from($stateRaw) : null;

		$result = $this->manager->list(
			(string) $input->getArgument('type'),
			(int) $input->getArgument('id'),
			$user,
			$kind,
			$state,
			null,
			max(1, min(100, (int) $input->getOption('limit'))),
		);

		$rows = array_map(static fn (array $r): array => [
			$r['revisionNumber'],
			$r['kind'],
			$r['state'],
			$r['authorLabel'] ?? 'Redacted/System',
			$r['createdDate'],
			$r['changeNote'] ?? '',
		], $result['items']);
		$io->table(['#', 'Kind', 'State', 'Author', 'Created (UTC)', 'Note'], $rows);

		return Command::SUCCESS;
	}
}
