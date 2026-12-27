<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Config;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Transfer\Config\ConfigManifestRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:config:export',
	description: 'Export GitOps-eligible configuration into deterministic YAML manifests.',
)]
final class ConfigExportCommand extends Command
{
	public function __construct(
		private readonly ConfigManifestRepository $repository,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('dir', null, InputOption::VALUE_REQUIRED, 'Target manifest directory.', ConfigManifestRepository::DEFAULT_DIR)->
			addOption('types', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of config types to export.')->
			addOption('site', null, InputOption::VALUE_REQUIRED, 'Filter site-scoped config to a single site alias or UUID.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$dir = (string) $input->getOption('dir');
		$typesOpt = $input->getOption('types');
		$siteOpt = $input->getOption('site');

		$types = null;
		if (is_string($typesOpt) && '' !== trim($typesOpt)) {
			$types = array_values(array_filter(array_map('trim', explode(',', $typesOpt)), static fn (string $t): bool => '' !== $t));
		}
		$siteFilter = is_string($siteOpt) && '' !== trim($siteOpt) ? trim($siteOpt) : null;

		try {
			$result = $this->repository->export($dir, $types, $siteFilter);
		} catch (\Throwable $e) {
			$io->error('Config export failed: '.$e->getMessage());

			return 2;
		}

		$this->auditRecorder?->record(
			sprintf('Exported %d GitOps config item(s) and %d schema(s) to %s.', $result['exported'], $result['schemas'], $result['dir']),
			'config_export',
			'config_manifest',
			null,
			null,
			$result,
			[],
			null,
			'system',
		);

		$io->success(sprintf('Exported %d item(s) and %d JSON schema(s) to %s.', $result['exported'], $result['schemas'], $result['dir']));

		return Command::SUCCESS;
	}
}
