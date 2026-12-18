<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Service\EditorialCommentService;
use iikiti\Extension\EditorialComments\Service\EditorialCommentsSettings;
use iikiti\Extension\EditorialComments\Service\EditorialReviewTaskBridge;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class EditorialWorkflowEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private EditorialCommentsSettings $settings,
		private EditorialReviewTaskBridge $taskBridge,
		private EditorialCommentService $commentService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::SUBMITTED_FOR_REVIEW => 'onSubmittedForReview',
			ContentPublishingEvents::PUBLISHED => 'onPublished',
		];
	}

	public function onSubmittedForReview(ContentPublishingEvent $event): void
	{
		$site = $this->activeSite($event->siteId);
		if (!$site instanceof Site) {
			return;
		}
		$state = $this->entityManager->getRepository(ContentPublishingState::class)->findOneBy([
			'siteId' => $event->siteId,
			'objectId' => $event->objectId,
		]);
		$instance = $state?->getActiveWorkflowInstance();
		if (!$instance instanceof WorkflowInstance) {
			return;
		}

		$this->taskBridge->syncOpenThreadsOnSubmitForReview($event->objectId, $event->siteId, $instance);
	}

	public function onPublished(ContentPublishingEvent $event): void
	{
		$site = $this->activeSite($event->siteId);
		if (!$site instanceof Site) {
			return;
		}
		if (!$this->settings->forSite($site)['auto_resolve_on_publish']) {
			return;
		}

		$this->commentService->autoResolveOpenThreadsForObject($site, $event->objectId);
	}

	private function activeSite(int $siteId): ?Site
	{
		if ($siteId <= 0) {
			return null;
		}
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			return null;
		}
		if (!$this->activationChecker->isActiveForSite(EditorialCommentsBundle::PLUGIN_SLUG, $site)) {
			return null;
		}

		return $site;
	}
}
