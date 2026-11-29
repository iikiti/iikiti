<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

final readonly class PreviewLinkPruneBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return PreviewLinkPruneTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$days = max(1, (int) ($message->payload['retentionDays'] ?? 90));
		$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $days));

		$this->entityManager->getConnection()->executeStatement(
			sprintf(
				'DELETE FROM %s WHERE (revoked_at IS NOT NULL AND revoked_at < :cutoff) OR expires_at < :cutoff',
				$this->tableNames->resolve('content_preview_links'),
			),
			['cutoff' => $cutoff->format('Y-m-d H:i:sP')],
		);
	}
}
