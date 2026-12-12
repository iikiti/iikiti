<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\EventSubscriber;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use iikiti\Extension\ContentHealth\Service\ContentStalenessPolicyResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Resets review cadence timestamps when content is published and clears
 * pending review tracking when content is unpublished or archived.
 */
final readonly class ContentStalenessEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private SiteRepository $sites,
		private ContentHealthSettings $settings,
		private ContentStalenessPolicyResolver $policyResolver,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::PUBLISHED => 'onPublished',
			ContentPublishingEvents::UNPUBLISHED => 'onUnpublishedOrArchived',
			ContentPublishingEvents::ARCHIVED => 'onUnpublishedOrArchived',
		];
	}

	public function onPublished(ContentPublishingEvent $event): void
	{
		$site = $this->sites->find($event->siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			return;
		}
		$cfg = $this->settings->forSite($site);
		if (!$cfg['reset_cadence_on_publish']) {
			return;
		}

		try {
			$state = $this->entityManager->getRepository(ContentHealthReviewState::class)->findOneBy([
				'siteId' => $event->siteId,
				'objectType' => strtolower($event->objectType),
				'objectId' => $event->objectId,
			]);
			if (!$state instanceof ContentHealthReviewState) {
				$state = new ContentHealthReviewState($event->siteId, $event->objectType, $event->objectId);
				$this->entityManager->persist($state);
			}

			$policies = $this->entityManager->getRepository(ContentHealthReviewPolicy::class)->findBy([
				'siteId' => $event->siteId,
				'enabled' => true,
			]);
		} catch (TableNotFoundException) {
			return;
		}
		$pagePath = null;
		if ('page' === strtolower($event->objectType)) {
			$page = $this->entityManager->find(Page::class, $event->objectId);
			if ($page instanceof Page) {
				$pagePath = $page->getPagePath();
			}
		}

		$resolved = $this->policyResolver->resolve(
			$event->objectType,
			$pagePath,
			$state,
			$policies,
			$cfg['default_review_cadence_days'],
			$cfg['default_review_assignee_role'],
		);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$state->setLastReviewedAt($now)->
			setActiveWorkflowInstanceId(null)->
			setNextReviewDueAt($resolved['cadenceDays'] > 0 ? $now->modify(sprintf('+%d days', $resolved['cadenceDays'])) : null);
		$this->entityManager->flush();
	}

	public function onUnpublishedOrArchived(ContentPublishingEvent $event): void
	{
		try {
			$state = $this->entityManager->getRepository(ContentHealthReviewState::class)->findOneBy([
				'siteId' => $event->siteId,
				'objectType' => strtolower($event->objectType),
				'objectId' => $event->objectId,
			]);
		} catch (TableNotFoundException) {
			return;
		}
		if (!$state instanceof ContentHealthReviewState) {
			return;
		}
		$state->setActiveWorkflowInstanceId(null)->setNextReviewDueAt(null);
		$this->entityManager->flush();
	}
}
