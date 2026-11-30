<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\SearchReplace\SearchReplaceService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:content:search-replace',
	description: 'Search and replace across content (dry-run by default; --apply creates new revisions).',
)]
final class SearchReplaceCommand extends Command
{
	public function __construct(
		private readonly SearchReplaceService $service,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Site ID')->
			addOption('target', null, InputOption::VALUE_REQUIRED, 'Single target as type:id')->
			addOption('search', null, InputOption::VALUE_REQUIRED, 'Search string or regex')->
			addOption('replace', null, InputOption::VALUE_REQUIRED, 'Replacement text', '')->
			addOption('regex', null, InputOption::VALUE_NONE, 'Interpret --search as a regex')->
			addOption('case-sensitive', null, InputOption::VALUE_NONE, 'Case-sensitive matching')->
			addOption('whole-word', null, InputOption::VALUE_NONE, 'Whole-word matching (literal mode)')->
			addOption('locale', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Filter localized values by BCP 47 locale')->
			addOption('apply', null, InputOption::VALUE_NONE, 'Apply replacements (omit for dry-run)')->
			addOption('publish', null, InputOption::VALUE_NONE, 'Also publish modified drafts')->
			addOption('note', null, InputOption::VALUE_REQUIRED, 'Optional change note')->
			addOption('as-user', null, InputOption::VALUE_REQUIRED, 'Acting user ID (required)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$user = ContentRevisionCommandSupport::requireUser($this->entityManager, $input->getOption('as-user'));
		$search = $input->getOption('search');
		if (!is_string($search) || '' === $search) {
			throw new \InvalidArgumentException('--search is required.');
		}

		$siteId = (int) ($input->getOption('site') ?? 0);
		$targetType = null;
		$targetId = null;
		$targetOpt = $input->getOption('target');
		if (is_string($targetOpt) && '' !== $targetOpt) {
			$parts = explode(':', $targetOpt, 2);
			if (2 !== count($parts) || !ctype_digit($parts[1])) {
				throw new \InvalidArgumentException('--target must have the form type:id');
			}
			$targetType = $parts[0];
			$targetId = (int) $parts[1];
		} elseif ($siteId <= 0) {
			throw new \InvalidArgumentException('Provide --site=<id> or --target=<type:id>.');
		}

		/** @var list<string> $rawLocales */
		$rawLocales = $input->getOption('locale');
		$locales = [] === $rawLocales ? null : $rawLocales;

		$preview = $this->service->preview(
			$user,
			$siteId,
			$search,
			(bool) $input->getOption('regex'),
			(bool) $input->getOption('case-sensitive'),
			(bool) $input->getOption('whole-word'),
			$locales,
			$targetType,
			$targetId,
		);

		$io->writeln(sprintf('Dry run: %d match(es) across %d target(s)%s.', $preview['totalMatches'], $preview['targetCount'], true === $preview['truncated'] ? ' (truncated)' : ''));
		if (true !== $input->getOption('apply')) {
			foreach (array_slice($preview['matches'], 0, 20) as $m) {
				$io->writeln(sprintf(' - %s #%d [%s] %s', $m['targetType'], $m['targetId'], $m['fieldPath'], $m['matched']));
			}

			return Command::SUCCESS;
		}

		$note = $input->getOption('note');
		$applied = $this->service->apply(
			$user,
			$siteId,
			$preview['previewId'],
			'all',
			(string) $input->getOption('replace'),
			is_string($note) ? $note : null,
			(bool) $input->getOption('publish'),
		);

		if ('batch' === ($applied['mode'] ?? '')) {
			$io->success(sprintf('Queued batch job %s (%d targets).', $applied['batchJobId'], $applied['targetCount']));
		} else {
			$io->success(sprintf('Updated %d target(s), %d replacement(s), %d stale skipped.', $applied['updatedTargets'], $applied['replacedCount'], $applied['staleTargets']));
		}

		return Command::SUCCESS;
	}
}
