<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\Telemetry\Report\AnonymousReportBuilder;
use iikiti\Extension\Telemetry\Report\AnonymousReportSender;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:telemetry:report',
	description: 'Previews or sends the opt-in anonymous iikiti telemetry report.',
)]
final class TelemetryReportCommand extends Command
{
	public function __construct(
		private readonly AnonymousReportBuilder $builder,
		private readonly AnonymousReportSender $sender,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->
			addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the exact JSON payload without sending.')->
			addOption('send', null, InputOption::VALUE_NONE, 'Send the report immediately if opted in.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		if (true === $input->getOption('dry-run') || true !== $input->getOption('send')) {
			$payload = $this->builder->build();
			$output->writeln(json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));

			return Command::SUCCESS;
		}

		$result = $this->sender->sendIfDue(ignoreCadence: true);
		$status = $result['status'];

		if (AnonymousReportSender::STATUS_SENT === $status) {
			$this->auditRecorder?->record(
				summary: 'Sent anonymous telemetry report',
				action: 'telemetry_report_sent',
				objectType: 'telemetry_settings',
				details: ['status' => $status],
				actorType: 'system',
			);
			$io->success('Anonymous telemetry report sent.');

			return Command::SUCCESS;
		}

		if (AnonymousReportSender::STATUS_FAILED === $status) {
			$io->error('Anonymous telemetry report failed: '.($result['error'] ?? 'unknown'));

			return Command::FAILURE;
		}

		$io->note('Report status: '.$status);

		return Command::SUCCESS;
	}
}
