<?php

declare(strict_types=1);

namespace iikiti\CMS\Command;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\OutboundRegistry\OutboundChannelRegistrar;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'iikiti:outbound:sync-registry', description: 'Synchronize all plugin-registered email notifications, webhooks, and third-party integrations into the global Outbound Registry.')]
final class SyncOutboundRegistryCommand extends Command
{
	public function __construct(
		private readonly OutboundChannelRegistrar $registrar,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Optional site ID filter');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$site = $input->getOption('site');
		$siteId = is_numeric($site) ? (int) $site : null;
		$count = $this->registrar->syncAllProviders($siteId);
		$this->auditRecorder?->record(
			sprintf('Synchronized %d outbound channel registration(s)', $count),
			'outbound_registry_synced',
			'outbound_registry',
			details: ['synchronized' => $count],
			siteId: $siteId,
			actorType: 'system',
		);
		$output->writeln(sprintf('Synchronized %d outbound channel registration(s).', $count));

		return Command::SUCCESS;
	}
}
