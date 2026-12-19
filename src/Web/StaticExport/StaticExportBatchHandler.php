<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Entity\Object\StaticExportTarget;
use iikiti\CMS\Entity\StaticExport\StaticExportBuild;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class StaticExportBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private StaticExportTargetRepository $targets,
		private EntityManagerInterface $entityManager,
		private MessageBusInterface $messageBus,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return StaticExportTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$payload = $message->payload;
		$siteId = is_numeric($payload['siteId'] ?? null) ? (int) $payload['siteId'] : 0;
		$targetId = is_numeric($payload['targetId'] ?? null) ? (int) $payload['targetId'] : 0;
		if ($siteId <= 0 || $targetId <= 0) {
			return;
		}

		$target = $this->targets->find($targetId, options: ['filterBySite' => false]);
		if (!$target instanceof StaticExportTarget || (string) $target->getSiteId() !== (string) $siteId || !$target->isEnabled()) {
			return;
		}

		$build = new StaticExportBuild($siteId, $targetId, 'schedule', null);
		$this->entityManager->persist($build);
		$this->entityManager->flush();

		$buildId = $build->getId() ?? 0;
		if ($buildId > 0) {
			$this->messageBus->dispatch(new RunStaticExportMessage($buildId, $siteId, $targetId));
		}
	}
}
