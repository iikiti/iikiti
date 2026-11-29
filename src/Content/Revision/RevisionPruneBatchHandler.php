<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Repository\ContentRevisionRepository;

final readonly class RevisionPruneBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(private ContentRevisionRepository $revisions)
	{
	}

	#[\Override]
	public function getType(): string
	{
		return RevisionPruneTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$days = max(1, (int) ($message->payload['retentionDays'] ?? 90));
		$siteId = isset($message->payload['siteId']) ? (int) $message->payload['siteId'] : null;
		$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $days));

		$deleted = $this->revisions->pruneAutosaves($cutoff, $siteId, false);
		$context->report(sprintf('Pruned %d autosave revision(s).', $deleted));
	}
}
