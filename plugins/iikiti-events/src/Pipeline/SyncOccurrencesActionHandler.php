<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Service\OccurrenceSyncService;

final readonly class SyncOccurrencesActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private OccurrenceSyncService $syncService,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(EventsBundle::PLUGIN_SLUG, (string) $siteId)) {
			return PipelineNodeResult::continue(['event_id' => 0, 'synced_count' => 0]);
		}

		$eventId = isset($context->inputs['event_id']) ? (int) $context->inputs['event_id'] : 0;
		/** @var Event|null $event */
		$event = $this->entityManager->getRepository(Event::class)->findOneBy([
			'id' => $eventId,
			'site' => $siteId,
		]);
		if (null === $event) {
			return PipelineNodeResult::continue(['event_id' => 0, 'synced_count' => 0]);
		}

		$count = $this->syncService->syncForEvent($event);

		return PipelineNodeResult::continue([
			'event_id' => (int) $event->getId(),
			'synced_count' => $count,
		]);
	}
}
