<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Command;

use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryRepository;
use iikiti\Extension\Webhooks\Service\WebhookReplayService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:webhooks:replay', description: 'Replay a single webhook delivery or dead-letter deliveries for a subscription.')]
final class WebhooksReplayCommand extends Command
{
	public function __construct(
		private readonly WebhookDeliveryRepository $deliveries,
		private readonly WebhookReplayService $replayService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->
			addOption('delivery', null, InputOption::VALUE_OPTIONAL, 'Specific delivery ID to replay')->
			addOption('subscription', null, InputOption::VALUE_OPTIONAL, 'Subscription ID for dead-letter replay')->
			addOption('dead-letter', null, InputOption::VALUE_NONE, 'Replay dead-letter deliveries for the subscription')->
			addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Maximum deliveries to replay', '50');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$deliveryOpt = $input->getOption('delivery');
		$subOpt = $input->getOption('subscription');

		if (is_numeric($deliveryOpt)) {
			$delivery = $this->deliveries->find((int) $deliveryOpt);
			if (!$delivery instanceof WebhookDelivery) {
				$io->error(sprintf('Delivery #%d not found.', (int) $deliveryOpt));

				return Command::FAILURE;
			}
			$newId = $this->replayService->replay($delivery->getSiteId(), (int) $delivery->getId());
			$io->success(sprintf('Replayed delivery #%d as #%d.', $delivery->getId(), $newId));

			return Command::SUCCESS;
		}

		if (is_numeric($subOpt) && (bool) $input->getOption('dead-letter')) {
			$limit = min(WebhookReplayService::MAX_BULK_REPLAY, max(1, (int) (is_numeric($input->getOption('limit')) ? $input->getOption('limit') : 50)));
			/** @var list<WebhookDelivery> $dead */
			$dead = $this->deliveries->findBy(
				['subscriptionId' => (int) $subOpt, 'status' => WebhookDelivery::STATUS_DEAD_LETTER],
				['createdAt' => 'DESC'],
				$limit,
			);
			if ([] === $dead) {
				$io->info('No dead-letter deliveries found for that subscription.');

				return Command::SUCCESS;
			}

			$siteId = $dead[0]->getSiteId();
			$ids = array_values(array_filter(array_map(static fn (WebhookDelivery $d): ?int => $d->getId(), $dead), 'is_int'));
			$result = $this->replayService->replayBulk($siteId, $ids);
			$io->success(sprintf('Replayed %d delivery(ies); %d failed.', count($result['replayedIds']), count($result['failedIds'])));

			return Command::SUCCESS;
		}

		$io->error('Specify either --delivery=<id> or --subscription=<id> --dead-letter.');

		return Command::INVALID;
	}
}
