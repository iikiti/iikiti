<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Command;

use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:webhooks:list', description: 'List configured outbound webhook subscriptions.')]
final class WebhooksListCommand extends Command
{
	public function __construct(
		private readonly WebhookSubscriptionRepository $subscriptions,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addOption('site', null, InputOption::VALUE_OPTIONAL, 'Filter by site ID');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$siteOpt = $input->getOption('site');
		if (null !== $siteOpt && !is_numeric($siteOpt)) {
			$io->error('--site must be a numeric site ID.');

			return Command::INVALID;
		}

		/** @var list<WebhookSubscription> $items */
		$items = null !== $siteOpt
			? $this->subscriptions->findBySite((int) $siteOpt)
			: $this->subscriptions->findBy([], ['siteId' => 'ASC', 'id' => 'DESC']);

		if ([] === $items) {
			$io->info('No webhook subscriptions found.');

			return Command::SUCCESS;
		}

		$rows = [];
		foreach ($items as $sub) {
			$status = !$sub->isEnabled()
				? 'disabled'
				: ($sub->isCircuitOpen() ? 'circuit_open' : 'active');
			$rows[] = [
				(string) $sub->getId(),
				(string) $sub->getSiteId(),
				$sub->getName(),
				$sub->getTargetUrl(),
				implode(', ', $sub->getEventTypes()),
				$status,
				(string) $sub->getConsecutiveFailures(),
			];
		}

		$io->table(['ID', 'Site', 'Name', 'Target URL', 'Events', 'Status', 'Failures'], $rows);

		return Command::SUCCESS;
	}
}
