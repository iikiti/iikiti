<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\Importers\Repository\ImportRunRepository;
use iikiti\Extension\Importers\Service\ImportCredentialVault;
use iikiti\Extension\Importers\Service\ImportStagingService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:import:prune',
	description: 'Remove expired importer staging directories and stale credentials.',
)]
final class ImportPruneCommand extends Command
{
	public function __construct(
		private readonly ImportRunRepository $runs,
		private readonly ImportStagingService $staging,
		private readonly ImportCredentialVault $credentials,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Prune runs whose expires_at is before now minus this interval (e.g. 0 hours, 24 hours)', '0 seconds');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$offset = trim((string) $input->getOption('older-than'));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$cutoff = '' !== $offset && '0 seconds' !== $offset ? $now->modify('-'.$offset) : $now;

		$expired = $this->runs->findExpiredWithStaging($cutoff);
		$pruned = 0;
		foreach ($expired as $run) {
			$runId = $run->getId() ?? 0;
			if ($runId > 0) {
				$this->credentials->delete($runId);
			}
			$this->staging->cleanupRunDir($run->getStagingDir());
			$run->setStagingDir(null);
			++$pruned;
		}
		$prunedCreds = $this->credentials->pruneExpired($cutoff);
		if ($pruned > 0 || $prunedCreds > 0) {
			$this->entityManager->flush();
			$this->auditRecorder?->record(
				sprintf('Pruned %d expired import staging directory(ies) and %d stale credential(s)', $pruned, $prunedCreds),
				'import_run_pruned',
				'import_run',
				details: ['prunedCount' => $pruned, 'prunedCredentials' => $prunedCreds],
				actorType: 'system',
			);
		}

		$io->success(sprintf('Pruned %d expired import run(s) and %d stale credential(s).', $pruned, $prunedCreds));

		return Command::SUCCESS;
	}
}
