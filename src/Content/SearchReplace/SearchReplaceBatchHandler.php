<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Batch\PermanentBatchMessageFailure;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;

/** Executes one target item of a site-wide Search & Replace batch job as the job creator. */
final readonly class SearchReplaceBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private SearchReplaceTargetApplier $applier,
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return SearchReplaceService::BATCH_MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$creatorId = $this->connection->fetchOne(
			sprintf('SELECT created_by_user_id FROM %s WHERE id = :id', $this->tableNames->resolve('batch_jobs')),
			['id' => $context->batchId],
		);
		$user = is_scalar($creatorId) && '' !== (string) $creatorId ?
			$this->entityManager->find(User::class, $creatorId) :
			null;
		if (!$user instanceof User) {
			throw new PermanentBatchMessageFailure('Batch creator user no longer exists.');
		}

		$p = $message->payload;
		/** @var list<string>|null $locales */
		$locales = is_array($p['locales'] ?? null) ? $p['locales'] : null;
		/** @var array<string,list<int>|true>|null $selected */
		$selected = is_array($p['selected'] ?? null) ? $p['selected'] : null;

		$result = $this->applier->apply(
			$user,
			(int) $p['siteId'],
			(string) $p['targetType'],
			(int) $p['targetId'],
			(string) $p['basisHash'],
			(string) $p['search'],
			(string) $p['replacement'],
			(bool) ($p['regex'] ?? false),
			(bool) ($p['caseSensitive'] ?? false),
			(bool) ($p['wholeWord'] ?? false),
			$locales,
			$selected,
			is_string($p['note'] ?? null) ? $p['note'] : null,
			(bool) ($p['publish'] ?? false),
			(string) $p['runId'],
		);

		if ('forbidden' === $result['status']) {
			$context->report(sprintf('Skipped %s #%d: insufficient permissions.', $p['targetType'], $p['targetId']));
		} elseif ('stale' === $result['status']) {
			$context->report(sprintf('Skipped %s #%d: draft changed since preview.', $p['targetType'], $p['targetId']));
		}
	}
}
