<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;

final readonly class ScheduledContentBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private ScheduledContentProcessor $processor,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return ScheduledContentTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$limit = max(1, min(500, (int) ($message->payload['limit'] ?? 50)));
		$this->processor->processDue(null, $limit);
	}
}
