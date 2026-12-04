<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\Extension\Redirects\Service\NotFoundMonitorService;

final readonly class RedirectNotFoundPruneBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private NotFoundMonitorService $monitor,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return RedirectNotFoundPruneTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$siteId = is_numeric($message->payload['siteId'] ?? null) ? (int) $message->payload['siteId'] : null;
		$retentionDays = is_numeric($message->payload['retentionDays'] ?? null) ? (int) $message->payload['retentionDays'] : null;

		$this->monitor->prune($siteId, $retentionDays);
	}
}
