<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditLogExporter;
use iikiti\CMS\Audit\AuditLogFilter;
use iikiti\CMS\Audit\AuditRecorder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:audit:export',
	description: 'Stream audit log entries to CSV or NDJSON with an optional SHA-256 integrity manifest.',
)]
final class AuditLogExportCommand extends Command
{
	public function __construct(
		private readonly AuditLogExporter $exporter,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Export format: ndjson or csv', AuditLogExporter::FORMAT_NDJSON)->
			addOption('from', null, InputOption::VALUE_REQUIRED, 'Start timestamp (ISO-8601)')->
			addOption('to', null, InputOption::VALUE_REQUIRED, 'End timestamp (ISO-8601)')->
			addOption('action', null, InputOption::VALUE_REQUIRED, 'Filter by action name')->
			addOption('actor-type', null, InputOption::VALUE_REQUIRED, 'Filter by actor type (user|system)')->
			addOption('object-type', null, InputOption::VALUE_REQUIRED, 'Filter by object type')->
			addOption('actor-id', null, InputOption::VALUE_REQUIRED, 'Filter by actor user ID')->
			addOption('site-id', null, InputOption::VALUE_REQUIRED, 'Filter by site ID')->
			addOption('no-sub-events', null, InputOption::VALUE_NONE, 'Exclude nested sub-events')->
			addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file path (defaults to stdout)')->
			addOption('manifest', 'm', InputOption::VALUE_REQUIRED, 'Write SHA-256 manifest JSON to this path');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$format = (string) $input->getOption('format');

		$filter = AuditLogFilter::fromArray([
			'from' => $input->getOption('from'),
			'to' => $input->getOption('to'),
			'action' => $input->getOption('action'),
			'actorType' => $input->getOption('actor-type'),
			'objectType' => $input->getOption('object-type'),
			'actorId' => $input->getOption('actor-id'),
			'siteId' => $input->getOption('site-id'),
			'includeSubEvents' => true !== $input->getOption('no-sub-events'),
		]);

		$outputPath = $input->getOption('output');
		$manifestPath = $input->getOption('manifest');

		if (\is_string($outputPath) && '' !== trim($outputPath)) {
			$stream = fopen($outputPath, 'wb');
			if (false === $stream) {
				$io->error(sprintf('Cannot open "%s" for writing.', $outputPath));

				return Command::FAILURE;
			}
			@chmod($outputPath, 0o600);
			$closeStream = true;
			$fileName = basename($outputPath);
		} else {
			$stream = \STDOUT;
			$closeStream = false;
			$fileName = 'stdout.'.$format;
		}

		try {
			$stats = $this->exporter->exportToStream($filter, $format, $stream);
		} finally {
			if ($closeStream) {
				fclose($stream);
			}
		}

		$manifest = $this->exporter->buildManifest($filter, $format, $fileName, $stats, ['type' => 'cli']);

		if (\is_string($manifestPath) && '' !== trim($manifestPath)) {
			file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
			@chmod($manifestPath, 0o600);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Exported %d audit log event(s) via CLI as %s', $stats['rowCount'], $format),
			action: 'audit_exported',
			objectType: 'AuditLogEntry',
			details: [
				'channel' => 'cli',
				'format' => $format,
				'filters' => $filter->toArray(),
				'rowCount' => $stats['rowCount'],
				'subEventCount' => $stats['subEventCount'],
				'sha256' => $stats['sha256'],
			],
			siteId: $filter->siteId,
			actorType: 'system',
		);
		$this->entityManager->flush();

		if ($closeStream) {
			$io->success(sprintf('Exported %d top-level audit event(s) (%d sub-events, SHA-256: %s) to %s', $stats['rowCount'], $stats['subEventCount'], $stats['sha256'], $outputPath));
		}

		return Command::SUCCESS;
	}
}
