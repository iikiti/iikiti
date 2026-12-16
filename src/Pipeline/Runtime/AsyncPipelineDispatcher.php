<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Runtime;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineRun;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Pipeline\Message\ExecutePipelineRunMessage;
use iikiti\CMS\Pipeline\Security\PipelinePayloadRedactor;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;
use iikiti\CMS\Repository\Pipeline\PipelineRunRepository;
use iikiti\CMS\Repository\Pipeline\PipelineVersionRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final readonly class AsyncPipelineDispatcher
{
	public const MAX_RECURSION_DEPTH = 3;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private PipelineRepository $pipelineRepository,
		private PipelineVersionRepository $versionRepository,
		private PipelineRunRepository $runRepository,
		private MessageBusInterface $messageBus,
		private PipelinePayloadRedactor $redactor,
	) {
	}

	/**
	 * Dispatches all matching enabled published pipelines for (siteId, triggerKey),
	 * applying site-over-global shadowing by definition_key so global defaults do not
	 * duplicate site-customized pipelines.
	 *
	 * @param array<string, mixed> $triggerPayload
	 *
	 * @return list<PipelineRun>
	 */
	public function dispatch(
		int $siteId,
		string $triggerKey,
		array $triggerPayload = [],
		?string $correlationId = null,
		?string $idempotencyKey = null,
		int $recursionDepth = 0,
	): array {
		$maxDepth = 'core.pipeline.failed' === $triggerKey ? 1 : self::MAX_RECURSION_DEPTH;
		if ($recursionDepth >= $maxDepth) {
			return [];
		}

		if (null === $this->connection->fetchOne("SELECT to_regclass('pipeline_trigger_index')")) {
			// SchemaTool test schemas omit non-entity index tables; avoid aborting open PostgreSQL transactions.
			return [];
		}

		$rows = $this->connection->fetchAllAssociative(
			'SELECT ti.site_id, ti.pipeline_id, ti.pipeline_version_id, p.definition_key
			 FROM pipeline_trigger_index ti
			 INNER JOIN pipelines p ON p.id = ti.pipeline_id
			 WHERE ti.trigger_key = :trigger_key
			   AND ti.site_id IN (:site_id, 0)
			   AND p.enabled = TRUE
			 ORDER BY ti.site_id DESC, ti.priority ASC, ti.pipeline_id ASC',
			['trigger_key' => $triggerKey, 'site_id' => $siteId],
		);

		$shadowedDefinitionKeys = [];
		$selected = [];
		$pipelineIds = [];
		$versionIds = [];
		foreach ($rows as $row) {
			$rowSiteId = (int) $row['site_id'];
			$defKey = is_string($row['definition_key'] ?? null) ? $row['definition_key'] : null;

			if ($rowSiteId === $siteId && null !== $defKey) {
				$shadowedDefinitionKeys[$defKey] = true;
			} elseif (0 === $rowSiteId && null !== $defKey && isset($shadowedDefinitionKeys[$defKey])) {
				continue;
			}

			$selected[] = $row;
			$pipelineIds[] = (int) $row['pipeline_id'];
			$versionIds[] = (int) $row['pipeline_version_id'];
		}

		if ([] === $selected) {
			return [];
		}

		// Batch-load Pipeline and PipelineVersion entities (no N+1s)
		$pipelinesById = [];
		foreach ($this->pipelineRepository->findBy(['id' => array_values(array_unique($pipelineIds))]) as $p) {
			if (null !== $p->getId()) {
				$pipelinesById[$p->getId()] = $p;
			}
		}
		$versionsById = [];
		foreach ($this->versionRepository->findBy(['id' => array_values(array_unique($versionIds))]) as $v) {
			if (null !== $v->getId()) {
				$versionsById[$v->getId()] = $v;
			}
		}

		$runs = [];
		$redactedPayload = $this->redactor->redact($triggerPayload);
		$sharedCorrelation = $correlationId ?? Uuid::v4()->toRfc4122();

		foreach ($selected as $row) {
			$pipelineId = (int) $row['pipeline_id'];
			$versionId = (int) $row['pipeline_version_id'];

			if (null !== $idempotencyKey && null !== $this->runRepository->findOneByIdempotencyKey($siteId, $pipelineId, $idempotencyKey)) {
				continue;
			}

			$pipeline = $pipelinesById[$pipelineId] ?? null;
			$version = $versionsById[$versionId] ?? null;
			if (null === $pipeline || null === $version) {
				continue;
			}

			$run = new PipelineRun(
				runUuid: Uuid::v4()->toRfc4122(),
				siteId: $siteId,
				pipeline: $pipeline,
				pipelineVersion: $version,
				triggerKey: $triggerKey,
				executionMode: $pipeline->getExecutionMode(),
				correlationId: $sharedCorrelation,
				idempotencyKey: $idempotencyKey,
				triggerPayloadSummary: $redactedPayload,
			);

			$this->entityManager->persist($run);
			$runs[] = $run;
		}

		if ([] === $runs) {
			return [];
		}

		$this->entityManager->flush();

		foreach ($runs as $run) {
			$this->messageBus->dispatch(new ExecutePipelineRunMessage(
				runId: (int) $run->getId(),
				siteId: $siteId,
				triggerPayload: $triggerPayload,
				recursionDepth: $recursionDepth + 1,
			));
		}

		return $runs;
	}
}
