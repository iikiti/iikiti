<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceSubscriptions\Message\ProcessSubscriptionDunningAttemptMessage;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessSubscriptionDunningAttemptHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private SubscriptionDunningService $dunningService,
		private ?PublishedContentContext $publishedContext = null,
	) {
	}

	public function __invoke(ProcessSubscriptionDunningAttemptMessage $message): void
	{
		$site = $this->entityManager->find(Site::class, $message->siteId);
		if (!$site instanceof Site) {
			return;
		}

		SiteRegistry::pushSite($site);
		try {
			$run = fn () => $this->dunningService->attemptRetry(
				$message->siteId,
				$message->subscriptionId,
				$message->source,
			);
			if (null !== $this->publishedContext) {
				$this->publishedContext->runLiveOnly($run);
			} else {
				$run();
			}
		} finally {
			SiteRegistry::popSite();
		}
	}
}
