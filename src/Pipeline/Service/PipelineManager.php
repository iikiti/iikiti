<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Pipeline\Compiler\PipelineGraphCompiler;
use iikiti\CMS\Pipeline\Model\PipelineCompilationResult;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Repository\Pipeline\PipelineVersionRepository;

final readonly class PipelineManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private PipelineVersionRepository $versionRepository,
		private PipelineGraphCompiler $compiler,
		private PipelineCatalogCache $catalogCache,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function saveDraft(
		Pipeline $pipeline,
		PipelineGraph $graph,
		?int $actorUserId = null,
		?string $policyKey = null,
	): PipelineCompilationResult {
		$mode = PipelineExecutionMode::from($pipeline->getExecutionMode());
		$currentId = $pipeline->getCurrentVersionId();
		$current = null !== $currentId ? $this->entityManager->find(PipelineVersion::class, $currentId) : null;
		$baseline = null !== $current ? PipelineGraph::fromArray($current->getGraphJson()) : null;
		// Preserve authoritative policyKey so callers can never downgrade/strip security validators
		$effectivePolicyKey = $current?->getPolicyKey() ?? $policyKey;
		$lockPolicy = new PipelineLockPolicy(
			deletable: $pipeline->isDeletable(),
			editable: $pipeline->isEditable(),
			disableable: $pipeline->isDisableable(),
			duplicatable: $pipeline->isDuplicatable(),
		);

		$result = $this->compiler->compile($graph, $mode, $baseline, $lockPolicy, $effectivePolicyKey);
		if (!$result->valid) {
			foreach ($result->errors as $err) {
				if (str_contains($err->code, 'lock') || 'pipeline_not_editable' === $err->code) {
					$this->auditRecorder->record(
						action: 'pipeline_lock_violation',
						objectType: 'pipeline',
						objectId: (string) ($pipeline->getId() ?? $pipeline->getSlug()),
						summary: $err->message,
						siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
					);
					break;
				}
			}

			return $result;
		}

		$draftId = $pipeline->getDraftVersionId();
		$draft = null !== $draftId ? $this->entityManager->find(PipelineVersion::class, $draftId) : null;

		if (null !== $draft && PipelineVersion::STATUS_DRAFT === $draft->getStatus()) {
			$draft->updateGraph($graph->toArray(), $result->graphHash, $result->triggerKeys, $result->actionKeys);
		} else {
			$nextVersion = $this->versionRepository->getNextVersionNumber($pipeline);
			$draft = new PipelineVersion(
				pipeline: $pipeline,
				versionNumber: $nextVersion,
				graphJson: $graph->toArray(),
				graphHash: $result->graphHash,
				triggerKeys: $result->triggerKeys,
				actionKeys: $result->actionKeys,
				policyKey: $effectivePolicyKey,
				createdBy: $actorUserId,
			);
			$this->entityManager->persist($draft);
			$this->entityManager->flush();
			$pipeline->setDraftVersionId($draft->getId());
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			action: 'pipeline_updated',
			objectType: 'pipeline',
			objectId: (string) $pipeline->getId(),
			summary: sprintf('Saved draft v%d for pipeline "%s".', $draft->getVersionNumber(), $pipeline->getSlug()),
			siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
		);

		return $result;
	}

	public function publishDraft(Pipeline $pipeline): PipelineVersion
	{
		$draftId = $pipeline->getDraftVersionId();
		$draft = null !== $draftId ? $this->entityManager->find(PipelineVersion::class, $draftId) : null;
		if (null === $draft) {
			throw new \RuntimeException('No draft version available to publish.');
		}

		$currentId = $pipeline->getCurrentVersionId();
		$current = null !== $currentId ? $this->entityManager->find(PipelineVersion::class, $currentId) : null;
		$baseline = null !== $current ? PipelineGraph::fromArray($current->getGraphJson()) : null;
		$effectivePolicyKey = $current?->getPolicyKey() ?? $draft->getPolicyKey();
		$lockPolicy = new PipelineLockPolicy(
			deletable: $pipeline->isDeletable(),
			editable: $pipeline->isEditable(),
			disableable: $pipeline->isDisableable(),
			duplicatable: $pipeline->isDuplicatable(),
		);
		$recheck = $this->compiler->compile(
			PipelineGraph::fromArray($draft->getGraphJson()),
			PipelineExecutionMode::from($pipeline->getExecutionMode()),
			$baseline,
			$lockPolicy,
			$effectivePolicyKey,
		);
		if (!$recheck->valid) {
			throw new \RuntimeException('Draft failed pre-publish validation: ' . ($recheck->errors[0]->message ?? 'invalid graph'));
		}

		$this->connection->transactional(function () use ($pipeline, $draft, $current, $currentId): void {
			if (null !== $current && $currentId !== $draft->getId()) {
				$current->setStatus(PipelineVersion::STATUS_ARCHIVED);
			}

			$draft->setStatus(PipelineVersion::STATUS_PUBLISHED);
			$pipeline->setCurrentVersionId($draft->getId());
			$pipeline->setDraftVersionId(null);
			$this->entityManager->flush();

			$this->syncTriggerIndex($pipeline, $draft);
		});
		$this->catalogCache->invalidateAll();

		$this->auditRecorder->record(
			action: 'pipeline_published',
			objectType: 'pipeline',
			objectId: (string) $pipeline->getId(),
			summary: sprintf('Published v%d of pipeline "%s".', $draft->getVersionNumber(), $pipeline->getSlug()),
			siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
		);

		return $draft;
	}

	public function delete(Pipeline $pipeline): void
	{
		if (!$pipeline->isDeletable()) {
			throw new \DomainException(sprintf('Pipeline "%s" is locked and cannot be deleted.', $pipeline->getSlug()));
		}

		$id = $pipeline->getId();
		$slug = $pipeline->getSlug();
		$siteId = $pipeline->getSiteId();

		$this->entityManager->remove($pipeline);
		$this->entityManager->flush();
		$this->catalogCache->invalidateAll();

		$this->auditRecorder->record(
			action: 'pipeline_deleted',
			objectType: 'pipeline',
			objectId: (string) $id,
			summary: sprintf('Deleted pipeline "%s".', $slug),
			siteId: $siteId > 0 ? $siteId : null,
		);
	}

	public function setEnabled(Pipeline $pipeline, bool $enabled): void
	{
		if (!$enabled && !$pipeline->isDisableable()) {
			throw new \DomainException(sprintf('Pipeline "%s" cannot be disabled.', $pipeline->getSlug()));
		}

		$this->connection->transactional(function () use ($pipeline, $enabled): void {
			$pipeline->setEnabled($enabled);
			$this->entityManager->flush();

			$currentId = $pipeline->getCurrentVersionId();
			$current = null !== $currentId ? $this->entityManager->find(PipelineVersion::class, $currentId) : null;
			$this->syncTriggerIndex($pipeline, $enabled ? $current : null);
		});
		$this->catalogCache->invalidateAll();

		$this->auditRecorder->record(
			action: 'pipeline_updated',
			objectType: 'pipeline',
			objectId: (string) $pipeline->getId(),
			summary: sprintf('%s pipeline "%s".', $enabled ? 'Enabled' : 'Disabled', $pipeline->getSlug()),
			siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
		);
	}

	private function syncTriggerIndex(Pipeline $pipeline, ?PipelineVersion $publishedVersion): void
	{
		$pipelineId = $pipeline->getId();
		if (null === $pipelineId) {
			return;
		}

		$this->connection->executeStatement(
			'DELETE FROM pipeline_trigger_index WHERE pipeline_id = :pid',
			['pid' => $pipelineId],
		);

		if (null === $publishedVersion || !$pipeline->isEnabled()) {
			return;
		}

		foreach ($publishedVersion->getTriggerKeys() as $triggerKey) {
			$this->connection->executeStatement(
				'INSERT INTO pipeline_trigger_index (site_id, trigger_key, pipeline_id, pipeline_version_id, priority)
				 VALUES (:site_id, :trigger_key, :pipeline_id, :version_id, 0)
				 ON CONFLICT (site_id, trigger_key, pipeline_id) DO UPDATE SET pipeline_version_id = EXCLUDED.pipeline_version_id',
				[
					'site_id' => $pipeline->getSiteId(),
					'trigger_key' => $triggerKey,
					'pipeline_id' => $pipelineId,
					'version_id' => $publishedVersion->getId(),
				],
			);
		}
	}

	private function resolveBaselineGraph(Pipeline $pipeline): ?PipelineGraph
	{
		$currentId = $pipeline->getCurrentVersionId();
		if (null === $currentId) {
			return null;
		}
		$version = $this->entityManager->find(PipelineVersion::class, $currentId);

		return null !== $version ? PipelineGraph::fromArray($version->getGraphJson()) : null;
	}
}
