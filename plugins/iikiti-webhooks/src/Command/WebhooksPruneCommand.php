<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Command;

use iikiti\Extension\Webhooks\Batch\WebhookDeliveryPruneBatchHandler;
use iikiti\Extension\Webhooks\Batch\WebhookDeliveryPruneTaskProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:webhooks:prune', description: 'Prune expired webhook deliveries and expired rotated secrets.')]
final class WebhooksPruneCommand extends Command
{
	public function __construct(
		private readonly WebhookDeliveryPruneBatchHandler $pruner,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('days', null, InputOption::VALUE_OPTIONAL, 'Retention window in days (1-365)', (string) WebhookDeliveryPruneTaskProvider::DEFAULT_RETENTION_DAYS)->
			addOption('site', null, InputOption::VALUE_OPTIONAL, 'Optional site ID');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$daysRaw = $input->getOption('days');
		if (!is_numeric($daysRaw) || (int) $daysRaw < 1 || (int) $daysRaw > 365) {
			$io->error('--days must be an integer between 1 and 365.');

			return Command::INVALID;
		}
		$days = (int) $daysRaw;

		$siteRaw = $input->getOption('site');
		if (null !== $siteRaw && !is_numeric($siteRaw)) {
			$io->error('--site must be a numeric site ID.');

			return Command::INVALID;
		}
		$siteId = null !== $siteRaw ? (int) $siteRaw : null;

		$deleted = $this->pruner->pruneDeliveries($days, $siteId);
		$clearedSecrets = $this->pruner->clearExpiredPreviousSecrets($siteId);

		$io->success(sprintf('Pruned %d expired webhook delivery(ies) and cleared %d expired previous secret(s).', $deleted, $clearedSecrets));

		return Command::SUCCESS;
	}
}
