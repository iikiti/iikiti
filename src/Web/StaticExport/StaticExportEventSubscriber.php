<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Content\Release\Event\ContentReleaseEvent;
use iikiti\CMS\Content\Release\Event\ContentReleaseEvents;
use iikiti\CMS\Entity\StaticExport\StaticExportBuild;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;
use iikiti\CMS\Repository\StaticExport\StaticExportBuildRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Listens for content publishing and release events and schedules debounced
 * static exports or JAMstack deploy-hook triggers per `(siteId, targetId)`.
 */
final readonly class StaticExportEventSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private StaticExportTargetRepository $targets,
		private StaticExportBuildRepository $builds,
		private EntityManagerInterface $entityManager,
		private MessageBusInterface $messageBus,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::PUBLISHED => 'onPublishingEvent',
			ContentPublishingEvents::UNPUBLISHED => 'onPublishingEvent',
			ContentPublishingEvents::ARCHIVED => 'onPublishingEvent',
			ContentReleaseEvents::PUBLISHED => 'onReleaseEvent',
			ContentReleaseEvents::ROLLED_BACK => 'onReleaseEvent',
		];
	}

	public function onPublishingEvent(ContentPublishingEvent $event): void
	{
		$siteId = $event->siteId;
		if ($siteId <= 0) {
			return;
		}
		$path = sprintf('/%s/%d', $event->objectType, $event->objectId);
		$this->enqueueForSite($siteId, [$path]);
	}

	public function onReleaseEvent(ContentReleaseEvent $event): void
	{
		$siteId = $event->siteId;
		if ($siteId <= 0) {
			return;
		}
		$this->enqueueForSite($siteId, [sprintf('/_release/%d', $event->releaseId)]);
	}

	/** @param list<string> $paths */
	private function enqueueForSite(int $siteId, array $paths): void
	{
		$targets = $this->targets->findEnabledForSite($siteId, autoTriggerOnly: true);
		if ([] === $targets) {
			return;
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		foreach ($targets as $target) {
			$targetId = (int) ($target->getId() ?? 0);
			if ($targetId <= 0) {
				continue;
			}

			$existing = $this->builds->findPendingDebounced($siteId, $targetId);
			if ($existing instanceof StaticExportBuild) {
				$existing->addAffectedPaths($paths);
				$this->entityManager->flush();
				continue;
			}

			$debounceSeconds = $target->getDebounceSeconds();
			$build = new StaticExportBuild($siteId, $targetId, 'event', null);
			$build->addAffectedPaths($paths);
			$build->setDebounceUntil($now->modify(sprintf('+%d seconds', $debounceSeconds)));
			$this->entityManager->persist($build);
			$this->entityManager->flush();

			$buildId = $build->getId() ?? 0;
			if ($buildId > 0) {
				$this->messageBus->dispatch(
					new RunStaticExportMessage($buildId, $siteId, $targetId),
					[new DelayStamp($debounceSeconds * 1000)],
				);
			}
		}
	}
}
