<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;

/**
 * Processes chunked staging and finalization items for large
 * {@see ContentTypeDefinition} schema migrations.
 */
final readonly class SchemaMigrationBatchHandler implements BatchMessageHandlerInterface
{
	public const MESSAGE_TYPE = 'content_type_schema_migration';

	public function __construct(
		private ContentTypeDefinitionRepository $contentTypes,
		private SchemaMigrationExecutor $executor,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return self::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$payload = $message->payload;
		$phase = (string) ($payload['phase'] ?? 'stage');
		$runId = (int) ($payload['runId'] ?? 0);
		$ctId = (int) ($payload['contentTypeId'] ?? 0);
		$actorId = (int) ($payload['actorId'] ?? 0);
		$actorType = (string) ($payload['actorType'] ?? 'user');

		$ct = $this->contentTypes->find($ctId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$ct instanceof ContentTypeDefinition) {
			$this->executor->failRun($runId, sprintf('Content type #%d not found during batch migration.', $ctId));

			return;
		}

		if ($context->isCancellationRequested()) {
			$this->executor->cancelRun($runId, $ct, $actorId, $actorType);
			$context->report(sprintf('Cancelled schema migration #%d.', $runId));

			return;
		}

		/** @var list<array<string, mixed>> $currentSchema */
		$currentSchema = is_array($payload['currentSchema'] ?? null) ? $payload['currentSchema'] : [];
		/** @var list<array<string, mixed>> $proposedSchema */
		$proposedSchema = is_array($payload['proposedSchema'] ?? null) ? $payload['proposedSchema'] : [];
		$operations = FieldMigrationOperation::parseList(is_array($payload['operations'] ?? null) ? $payload['operations'] : []);

		try {
			if ('stage' === $phase) {
				/** @var list<int> $entryIds */
				$entryIds = array_map('intval', is_array($payload['entryIds'] ?? null) ? $payload['entryIds'] : []);
				$res = $this->executor->stageChunk($runId, $ct, $currentSchema, $proposedSchema, $operations, $entryIds);
				$context->report(sprintf('Staged %d value(s) (%d failed) for run #%d.', $res['staged'], $res['failed'], $runId));

				return;
			}

			if ('finalize' === $phase) {
				$totalEntries = (int) ($payload['totalEntries'] ?? 0);
				$res = $this->executor->finalizeRun($runId, $ct, $proposedSchema, $operations, $totalEntries, $actorId, $actorType);
				$context->report(sprintf('Finalized schema migration #%d (v%d).', $runId, (int) $res['schemaVersion']));
			}
		} catch (\Throwable $e) {
			$this->executor->failRun($runId, $e->getMessage(), $ct, $actorId, $actorType);

			throw $e;
		}
	}
}
