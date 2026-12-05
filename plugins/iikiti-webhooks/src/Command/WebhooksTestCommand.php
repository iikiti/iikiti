<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Command;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use iikiti\Extension\Webhooks\Service\WebhookSubscriptionManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'iikiti:webhooks:test', description: 'Enqueue a signed test ping delivery for a webhook subscription.')]
final class WebhooksTestCommand extends Command
{
	public function __construct(
		private readonly WebhookSubscriptionRepository $subscriptions,
		private readonly WebhookSubscriptionManager $manager,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this->addArgument('subscription-id', InputArgument::REQUIRED, 'Webhook subscription ID');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$idArg = $input->getArgument('subscription-id');
		if (!is_numeric($idArg)) {
			$io->error('subscription-id must be a numeric ID.');

			return Command::INVALID;
		}

		$subscription = $this->subscriptions->find((int) $idArg);
		if (!$subscription instanceof WebhookSubscription) {
			$io->error(sprintf('Webhook subscription #%d not found.', (int) $idArg));

			return Command::FAILURE;
		}

		$site = $this->entityManager->find(Site::class, $subscription->getSiteId());
		if (!$site instanceof Site) {
			$io->error(sprintf('Owning site #%d not found.', $subscription->getSiteId()));

			return Command::FAILURE;
		}

		$deliveryId = $this->manager->sendTest($site, (int) $subscription->getId());
		$io->success(sprintf('Enqueued test webhook delivery #%d for subscription #%d (%s).', $deliveryId, $subscription->getId(), $subscription->getName()));

		return Command::SUCCESS;
	}
}
