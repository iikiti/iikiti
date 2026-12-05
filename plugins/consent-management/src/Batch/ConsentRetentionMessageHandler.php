<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Batch;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\Extension\ConsentManagement\Entity\ConsentSyncToken;
use iikiti\Extension\ConsentManagement\Repository\ConsentReceiptRepository;

/**
 * Handles scheduled `consent_retention_prune` batch messages by deleting
 * expired consent receipts and expired/consumed sync tokens.
 */
final readonly class ConsentRetentionMessageHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ConsentReceiptRepository $receiptRepository,
		private AuditRecorder $auditRecorder,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return ConsentRetentionTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$payload = $message->payload;
		$days = max(30, min(3650, (int) ($payload['retentionDays'] ?? 1095)));
		$cutoff = (new \DateTimeImmutable())->modify(sprintf('-%d days', $days));

		$prunedReceipts = $this->receiptRepository->pruneOlderThan($cutoff);
		$prunedTokensCount = $this->entityManager->createQueryBuilder()->
			delete(ConsentSyncToken::class, 't')->
			andWhere('t.expiresAt < :now OR t.consumedAt IS NOT NULL')->
			setParameter('now', new \DateTimeImmutable())->
			getQuery()->
			execute();

		$siteId = isset($payload['siteId']) && is_numeric($payload['siteId']) ? (int) $payload['siteId'] : 0;
		$this->auditRecorder->record(
			summary: sprintf('Pruned %d expired consent receipts and %d sync tokens (retention %d days)', $prunedReceipts, $prunedTokensCount, $days),
			action: 'consent_retention_pruned',
			objectType: 'ConsentReceipt',
			objectId: null,
			beforeState: null,
			afterState: ['prunedReceipts' => $prunedReceipts, 'prunedTokens' => $prunedTokensCount, 'retentionDays' => $days],
			siteId: $siteId,
			actorType: 'system',
		);
	}
}
