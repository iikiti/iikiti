<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\Redirects\Service\NotFoundMonitorService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:redirects:prune-404',
	description: 'Prunes expired unresolved 404 monitor logs.',
)]
final class PruneNotFoundLogsCommand extends Command
{
	public function __construct(
		private readonly NotFoundMonitorService $monitor,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('site', null, InputOption::VALUE_OPTIONAL, 'Optional site ID to prune')->
			addOption('days', null, InputOption::VALUE_OPTIONAL, 'Optional retention override in days');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteOpt = $input->getOption('site');
		$daysOpt = $input->getOption('days');

		$siteId = is_numeric($siteOpt) ? (int) $siteOpt : null;
		$days = is_numeric($daysOpt) ? (int) $daysOpt : null;

		$deleted = $this->monitor->prune($siteId, $days);
		if ($deleted > 0) {
			$this->auditRecorder?->record(
				summary: sprintf('Pruned %d expired 404 monitor log(s)', $deleted),
				action: 'not_found_pruned',
				objectType: 'redirect_not_found_logs',
				details: ['deleted' => $deleted, 'days' => $days],
				siteId: null !== $siteId && $siteId > 0 ? $siteId : null,
				actorType: 'system',
			);
		}
		$io->success(sprintf('Pruned %d expired 404 monitor log(s).', $deleted));

		return Command::SUCCESS;
	}
}
