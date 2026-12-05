<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Command;

use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\TelemetryGate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
	name: 'iikiti:telemetry:check',
	description: 'Validates OTLP telemetry configuration and sends one test metric.',
)]
final class TelemetryCheckCommand extends Command
{
	public function __construct(
		private readonly TelemetryConfig $config,
		private readonly TelemetryGate $gate,
		private readonly MeterProviderFactory $providerFactory,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		$io->definitionList(
			['TELEMETRY_ENABLED' => $this->config->enabled ? 'true' : 'false'],
			['Gate active' => $this->gate->isEnabled() ? 'yes' : 'no'],
			['OTLP endpoint' => $this->config->getRedactedOtlpEndpoint()],
			['Headers configured' => $this->config->hasOtlpHeaders() ? 'yes' : 'no'],
			['Timeout (ms)' => (string) $this->config->exportTimeoutMs],
		);

		$provider = $this->providerFactory->getProvider();
		$provider->getMeter('iikiti.telemetry.check')->createCounter('iikiti.telemetry.check', '{check}', 'Manual telemetry connectivity check')->add(1);
		$ok = $this->providerFactory->forceFlush();

		if (!$ok) {
			$io->error('OTLP metric export failed.');

			return Command::FAILURE;
		}

		$io->success('Test metric exported successfully.');

		return Command::SUCCESS;
	}
}
