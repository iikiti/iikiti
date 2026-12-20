<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Reference\EntityImpactConflictException;
use iikiti\CMS\Content\Reference\ImpactGuardService;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineRun;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;
use iikiti\CMS\Pipeline\Compiler\PipelineGraphCompiler;
use iikiti\CMS\Pipeline\Message\ExecutePipelineRunMessage;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineContextLinkRegistry;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Service\PipelineManager;
use iikiti\CMS\Pipeline\Socket\PipelineSocketTypeRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;
use iikiti\CMS\Repository\Pipeline\PipelineRunRepository;
use iikiti\CMS\Repository\Pipeline\PipelineRunStepRepository;
use iikiti\CMS\Repository\Pipeline\PipelineVersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/api/admin/pipelines')]
#[IsGranted('ROLE_ADMIN')]
final class PipelineAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PipelineRepository $pipelineRepository,
		private readonly PipelineVersionRepository $versionRepository,
		private readonly PipelineRunRepository $runRepository,
		private readonly PipelineRunStepRepository $runStepRepository,
		private readonly PipelineManager $pipelineManager,
		private readonly PipelineGraphCompiler $compiler,
		private readonly PipelineTriggerRegistry $triggerRegistry,
		private readonly PipelineActionRegistry $actionRegistry,
		private readonly PipelineSocketTypeRegistry $socketTypeRegistry,
		private readonly PipelineContextLinkRegistry $contextLinkRegistry,
		private readonly MessageBusInterface $messageBus,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/catalog', name: 'api_admin_pipelines_catalog', methods: ['GET'])]
	public function catalog(): JsonResponse
	{
		$triggers = array_values(array_map(
			static fn ($t): array => $t->toArray(),
			$this->triggerRegistry->all(onlyActive: true),
		));
		$actions = array_values(array_map(
			static fn ($a): array => $a->toArray(),
			$this->actionRegistry->all(onlyActive: true),
		));
		$socketTypes = array_values(array_map(
			static fn ($s): array => $s->toArray(),
			$this->socketTypeRegistry->all(),
		));

		return new JsonResponse([
			'triggers' => $triggers,
			'actions' => $actions,
			'socketTypes' => $socketTypes,
		]);
	}

	#[Route('', name: 'api_admin_pipelines_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->resolveScopedSiteId($request);
		$plugin = $request->query->get('plugin');
		$category = $request->query->get('category');
		$mode = $request->query->get('executionMode');
		$contextType = $request->query->get('contextType');
		$contextId = $request->query->get('contextId');
		$search = trim($request->query->getString('search', ''));
		$groupBy = $request->query->getString('groupBy', 'plugin');

		$criteria = ['siteId' => $siteId];
		if (is_string($plugin) && '' !== $plugin) {
			$criteria['ownerPlugin'] = 'core' === $plugin ? null : $plugin;
		}
		if (is_string($category) && '' !== $category) {
			$criteria['category'] = $category;
		}
		if (is_string($mode) && '' !== $mode) {
			$criteria['executionMode'] = $mode;
		}
		if (is_string($contextType) && '' !== $contextType) {
			$criteria['contextType'] = $contextType;
		}
		if (is_string($contextId) && '' !== $contextId) {
			$criteria['contextId'] = $contextId;
		}

		$pipelines = $this->pipelineRepository->findBy($criteria, ['name' => 'ASC']);
		$versionIds = [];
		foreach ($pipelines as $pipeline) {
			if (null !== $pipeline->getCurrentVersionId()) {
				$versionIds[] = $pipeline->getCurrentVersionId();
			}
			if (null !== $pipeline->getDraftVersionId()) {
				$versionIds[] = $pipeline->getDraftVersionId();
			}
		}
		$versionsById = [];
		if ([] !== $versionIds) {
			foreach ($this->versionRepository->findBy(['id' => array_values(array_unique($versionIds))]) as $v) {
				if (null !== $v->getId()) {
					$versionsById[$v->getId()] = $v;
				}
			}
		}

		$items = [];
		foreach ($pipelines as $pipeline) {
			if ('' !== $search && !str_contains(strtolower($pipeline->getName().' '.$pipeline->getSlug()), strtolower($search))) {
				continue;
			}
			$items[] = $this->serializePipeline($pipeline, includeGraph: false, versionsById: $versionsById);
		}

		return new JsonResponse([
			'siteId' => $siteId,
			'groupBy' => $groupBy,
			'items' => $items,
		]);
	}

	#[Route('', name: 'api_admin_pipelines_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->resolveScopedSiteId($request);
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return new JsonResponse(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$name = trim((string) ($data['name'] ?? ''));
		$slug = trim((string) ($data['slug'] ?? ''));
		$category = trim((string) ($data['category'] ?? 'custom'));
		$modeStr = trim((string) ($data['executionMode'] ?? PipelineExecutionMode::ASYNC->value));
		$mode = PipelineExecutionMode::tryFrom($modeStr);

		if ('' === $name || '' === $slug || null === $mode) {
			return new JsonResponse(['error' => 'Valid name, slug, and executionMode are required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		if (null !== $this->pipelineRepository->findOneBySiteAndSlug($siteId, $slug)) {
			return new JsonResponse(['error' => sprintf('Pipeline slug "%s" already exists for this scope.', $slug)], Response::HTTP_CONFLICT);
		}

		$pipeline = new Pipeline(
			siteId: $siteId,
			slug: $slug,
			name: $name,
			category: $category,
			executionMode: $mode->value,
			ownerType: 0 === $siteId ? 'app' : 'site',
		)->
			setDescription(is_string($data['description'] ?? null) ? $data['description'] : null)->
			setContext(
				is_string($data['contextType'] ?? null) ? $data['contextType'] : null,
				is_string($data['contextId'] ?? null) ? $data['contextId'] : null,
			);

		$this->entityManager->persist($pipeline);
		$this->entityManager->flush();

		$graph = is_array($data['graph'] ?? null) ? PipelineGraph::fromArray($data['graph']) : new PipelineGraph();
		$this->pipelineManager->saveDraft($pipeline, $graph);

		$this->auditRecorder->record(
			action: 'pipeline_created',
			objectType: 'pipeline',
			objectId: (string) $pipeline->getId(),
			summary: sprintf('Created pipeline "%s" (%s).', $pipeline->getName(), $pipeline->getSlug()),
			siteId: $siteId > 0 ? $siteId : null,
		);

		return new JsonResponse($this->serializePipeline($pipeline, includeGraph: true), Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_pipelines_get', methods: ['GET'])]
	public function getOne(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		return new JsonResponse($this->serializePipeline($pipeline, includeGraph: true));
	}

	#[Route('/{id<\d+>}', name: 'api_admin_pipelines_patch', methods: ['PATCH'])]
	public function patch(int $id, Request $request, ?ImpactGuardService $impactGuard = null): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return new JsonResponse(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if (array_key_exists('enabled', $data)) {
			$targetEnabled = (bool) $data['enabled'];
			if (!$targetEnabled && $pipeline->isEnabled()) {
				if (!$pipeline->isDisableable()) {
					return new JsonResponse(['error' => 'Pipeline is locked and cannot be disabled.'], Response::HTTP_FORBIDDEN);
				}
				if (null !== $impactGuard) {
					$force = $request->query->getBoolean('force') || true === ($data['force'] ?? false);
					$user = $this->getUser();
					try {
						$impactGuard->assertCanProceed(
							'pipeline',
							(string) $pipeline->getId(),
							'disable',
							$pipeline->getSiteId(),
							$force,
							$user instanceof User ? $user : null,
							crossSiteAdmin: 0 === $pipeline->getSiteId(),
						);
					} catch (EntityImpactConflictException $e) {
						return new JsonResponse($e->toResponsePayload(), Response::HTTP_CONFLICT);
					}
				}
			}
			try {
				$this->pipelineManager->setEnabled($pipeline, $targetEnabled);
			} catch (\DomainException $e) {
				return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
			}
		}

		$mutatedMeta = false;
		if (is_string($data['name'] ?? null) && '' !== trim($data['name'])) {
			if (!$pipeline->isEditable()) {
				return new JsonResponse(['error' => 'Pipeline is locked and cannot be edited.'], Response::HTTP_FORBIDDEN);
			}
			$pipeline->setName(trim($data['name']));
			$mutatedMeta = true;
		}
		if (array_key_exists('description', $data)) {
			if (!$pipeline->isEditable()) {
				return new JsonResponse(['error' => 'Pipeline is locked and cannot be edited.'], Response::HTTP_FORBIDDEN);
			}
			$pipeline->setDescription(is_string($data['description']) ? $data['description'] : null);
			$mutatedMeta = true;
		}
		$this->entityManager->flush();

		if ($mutatedMeta) {
			$this->auditRecorder->record(
				action: 'pipeline_updated',
				objectType: 'pipeline',
				objectId: (string) $pipeline->getId(),
				summary: sprintf('Updated metadata for pipeline "%s".', $pipeline->getSlug()),
				siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
			);
		}

		return new JsonResponse($this->serializePipeline($pipeline, includeGraph: true));
	}

	#[Route('/{id<\d+>}', name: 'api_admin_pipelines_delete', methods: ['DELETE'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function delete(int $id, Request $request, ?ImpactGuardService $impactGuard = null): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		if (!$pipeline->isDeletable()) {
			return new JsonResponse(['error' => 'Pipeline is locked and cannot be deleted.'], Response::HTTP_FORBIDDEN);
		}

		if (null !== $impactGuard) {
			$force = $request->query->getBoolean('force');
			$user = $this->getUser();
			try {
				$impactGuard->assertCanProceed(
					'pipeline',
					(string) $pipeline->getId(),
					'delete',
					$pipeline->getSiteId(),
					$force,
					$user instanceof User ? $user : null,
					crossSiteAdmin: 0 === $pipeline->getSiteId(),
				);
			} catch (EntityImpactConflictException $e) {
				return new JsonResponse($e->toResponsePayload(), Response::HTTP_CONFLICT);
			}
		}

		try {
			$this->pipelineManager->delete($pipeline);
		} catch (\DomainException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
		}

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	#[Route('/{id<\d+>}/draft', name: 'api_admin_pipelines_save_draft', methods: ['PUT'])]
	public function saveDraft(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_array($data['graph'] ?? null)) {
			return new JsonResponse(['error' => 'Missing graph payload.'], Response::HTTP_BAD_REQUEST);
		}

		$graph = PipelineGraph::fromArray($data['graph']);
		$result = $this->pipelineManager->saveDraft($pipeline, $graph);
		if (!$result->valid) {
			return new JsonResponse([
				'valid' => false,
				'errors' => array_map(static fn ($e): array => $e->toArray(), $result->errors),
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return new JsonResponse([
			'valid' => true,
			'graphHash' => $result->graphHash,
			'pipeline' => $this->serializePipeline($pipeline, includeGraph: true),
		]);
	}

	#[Route('/{id<\d+>}/validate', name: 'api_admin_pipelines_validate', methods: ['POST'])]
	public function validateGraph(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_array($data['graph'] ?? null)) {
			return new JsonResponse(['error' => 'Missing graph payload.'], Response::HTTP_BAD_REQUEST);
		}

		$currentId = $pipeline->getCurrentVersionId();
		$current = null !== $currentId ? $this->entityManager->find(PipelineVersion::class, $currentId) : null;
		$baseline = null !== $current ? PipelineGraph::fromArray($current->getGraphJson()) : null;

		$result = $this->compiler->compile(
			PipelineGraph::fromArray($data['graph']),
			PipelineExecutionMode::from($pipeline->getExecutionMode()),
			$baseline,
			new PipelineLockPolicy($pipeline->isDeletable(), $pipeline->isEditable(), $pipeline->isDisableable(), $pipeline->isDuplicatable()),
			$current?->getPolicyKey(),
		);

		return new JsonResponse([
			'valid' => $result->valid,
			'graphHash' => $result->graphHash,
			'topologicalOrder' => $result->topologicalOrder,
			'errors' => array_map(static fn ($e): array => $e->toArray(), $result->errors),
		]);
	}

	#[Route('/{id<\d+>}/publish', name: 'api_admin_pipelines_publish', methods: ['POST'])]
	public function publish(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		try {
			$version = $this->pipelineManager->publishDraft($pipeline);
		} catch (\RuntimeException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return new JsonResponse([
			'publishedVersion' => $version->getVersionNumber(),
			'pipeline' => $this->serializePipeline($pipeline, includeGraph: true),
		]);
	}

	#[Route('/{id<\d+>}/versions', name: 'api_admin_pipelines_versions', methods: ['GET'])]
	public function versions(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$versions = $this->versionRepository->findByPipelineOrdered($pipeline);

		return new JsonResponse([
			'items' => array_map(static fn (PipelineVersion $v): array => [
				'id' => $v->getId(),
				'versionNumber' => $v->getVersionNumber(),
				'status' => $v->getStatus(),
				'graphHash' => $v->getGraphHash(),
				'publishedAt' => $v->getPublishedAt()?->format(\DateTimeInterface::ATOM),
				'createdAt' => $v->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], $versions),
		]);
	}

	#[Route('/{id<\d+>}/versions/{versionId<\d+>}/rollback', name: 'api_admin_pipelines_rollback', methods: ['POST'])]
	public function rollback(int $id, int $versionId, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$version = $this->entityManager->find(PipelineVersion::class, $versionId);
		if (null === $version || $version->getPipeline()->getId() !== $pipeline->getId()) {
			return new JsonResponse(['error' => 'Version not found.'], Response::HTTP_NOT_FOUND);
		}

		$result = $this->pipelineManager->saveDraft($pipeline, PipelineGraph::fromArray($version->getGraphJson()), null, $version->getPolicyKey());
		if (!$result->valid) {
			return new JsonResponse([
				'valid' => false,
				'errors' => array_map(static fn ($e): array => $e->toArray(), $result->errors),
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$published = $this->pipelineManager->publishDraft($pipeline);
		$this->auditRecorder->record(
			action: 'pipeline_rolled_back',
			objectType: 'pipeline',
			objectId: (string) $pipeline->getId(),
			summary: sprintf('Rolled back pipeline "%s" to v%d (published as v%d).', $pipeline->getSlug(), $version->getVersionNumber(), $published->getVersionNumber()),
			siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
		);

		return new JsonResponse($this->serializePipeline($pipeline, includeGraph: true));
	}

	#[Route('/{id<\d+>}/duplicate', name: 'api_admin_pipelines_duplicate', methods: ['POST'])]
	public function duplicate(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!$pipeline->isDuplicatable()) {
			return new JsonResponse(['error' => 'Pipeline cannot be duplicated.'], Response::HTTP_FORBIDDEN);
		}

		$cloneSlug = $pipeline->getSlug().'-copy-'.substr(bin2hex(random_bytes(3)), 0, 6);
		$clone = new Pipeline(
			siteId: $pipeline->getSiteId(),
			slug: $cloneSlug,
			name: $pipeline->getName().' (Copy)',
			category: $pipeline->getCategory(),
			executionMode: $pipeline->getExecutionMode(),
			ownerType: 0 === $pipeline->getSiteId() ? 'app' : 'site',
		)->setDescription($pipeline->getDescription());

		$this->entityManager->persist($clone);
		$this->entityManager->flush();

		$sourceVersionId = $pipeline->getDraftVersionId() ?? $pipeline->getCurrentVersionId();
		$sourceVersion = null !== $sourceVersionId ? $this->entityManager->find(PipelineVersion::class, $sourceVersionId) : null;
		$graph = null !== $sourceVersion ? PipelineGraph::fromArray($sourceVersion->getGraphJson()) : new PipelineGraph();
		$this->pipelineManager->saveDraft($clone, $graph, null, $sourceVersion?->getPolicyKey());

		$this->auditRecorder->record(
			action: 'pipeline_created',
			objectType: 'pipeline',
			objectId: (string) $clone->getId(),
			summary: sprintf('Duplicated pipeline "%s" into "%s".', $pipeline->getSlug(), $clone->getSlug()),
			siteId: $clone->getSiteId() > 0 ? $clone->getSiteId() : null,
		);

		return new JsonResponse($this->serializePipeline($clone, includeGraph: true), Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}/runs', name: 'api_admin_pipelines_runs', methods: ['GET'])]
	public function runs(int $id, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$runs = $this->runRepository->findBy(['pipeline' => $pipeline], ['createdAt' => 'DESC'], 50);

		return new JsonResponse([
			'items' => array_map(static fn (PipelineRun $r): array => [
				'id' => $r->getId(),
				'runUuid' => $r->getRunUuid(),
				'status' => $r->getStatus(),
				'triggerKey' => $r->getTriggerKey(),
				'durationMs' => $r->getDurationMs(),
				'errorSummary' => $r->getErrorSummary(),
				'retryCount' => $r->getRetryCount(),
				'createdAt' => $r->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], $runs),
		]);
	}

	#[Route('/{id<\d+>}/runs/{runId<\d+>}', name: 'api_admin_pipelines_run_detail', methods: ['GET'])]
	public function runDetail(int $id, int $runId, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$run = $this->entityManager->find(PipelineRun::class, $runId);
		if (null === $run || $run->getPipeline()->getId() !== $pipeline->getId()) {
			return new JsonResponse(['error' => 'Run not found.'], Response::HTTP_NOT_FOUND);
		}

		$steps = $this->runStepRepository->findByRunOrdered($run);

		return new JsonResponse([
			'id' => $run->getId(),
			'runUuid' => $run->getRunUuid(),
			'status' => $run->getStatus(),
			'triggerKey' => $run->getTriggerKey(),
			'triggerPayloadSummary' => $run->getTriggerPayloadSummary(),
			'errorSummary' => $run->getErrorSummary(),
			'durationMs' => $run->getDurationMs(),
			'steps' => array_map(static fn ($s): array => [
				'nodeId' => $s->getNodeId(),
				'nodeKey' => $s->getNodeKey(),
				'nodeKind' => $s->getNodeKind(),
				'status' => $s->getStatus(),
				'attempt' => $s->getAttempt(),
				'inputSummary' => $s->getInputSummaryJson(),
				'outputSummary' => $s->getOutputSummaryJson(),
				'errorMessage' => $s->getErrorMessage(),
				'durationMs' => $s->getDurationMs(),
			], $steps),
		]);
	}

	#[Route('/{id<\d+>}/runs/{runId<\d+>}/replay', name: 'api_admin_pipelines_run_replay', methods: ['POST'])]
	public function replayRun(int $id, int $runId, Request $request): JsonResponse
	{
		$pipeline = $this->findScopedPipeline($id, $request);
		if (null === $pipeline) {
			return new JsonResponse(['error' => 'Pipeline not found.'], Response::HTTP_NOT_FOUND);
		}

		$run = $this->entityManager->find(PipelineRun::class, $runId);
		if (null === $run || $run->getPipeline()->getId() !== $pipeline->getId()) {
			return new JsonResponse(['error' => 'Run not found.'], Response::HTTP_NOT_FOUND);
		}
		if (!$pipeline->isEnabled() || PipelineExecutionMode::ASYNC->value !== $pipeline->getExecutionMode()) {
			return new JsonResponse(['error' => 'Only enabled async pipelines can be replayed.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if ($run->getPipelineVersion()->getId() !== $pipeline->getCurrentVersionId()) {
			return new JsonResponse(['error' => 'Cannot replay a run from an archived/superseded pipeline version.'], Response::HTTP_CONFLICT);
		}

		$replay = new PipelineRun(
			runUuid: Uuid::v4()->toRfc4122(),
			siteId: $run->getSiteId(),
			pipeline: $pipeline,
			pipelineVersion: $run->getPipelineVersion(),
			triggerKey: $run->getTriggerKey(),
			executionMode: $run->getExecutionMode(),
			correlationId: $run->getCorrelationId(),
			parentRunId: $run->getId(),
			triggerPayloadSummary: $run->getTriggerPayloadSummary(),
		);
		$this->entityManager->persist($replay);
		$this->entityManager->flush();

		$this->messageBus->dispatch(new ExecutePipelineRunMessage(
			runId: (int) $replay->getId(),
			siteId: $replay->getSiteId(),
			triggerPayload: $replay->getTriggerPayloadSummary() ?? [],
		));

		$this->auditRecorder->record(
			action: 'pipeline_replayed',
			objectType: 'pipeline',
			objectId: (string) $pipeline->getId(),
			summary: sprintf('Replayed run #%d as run #%d.', (int) $run->getId(), (int) $replay->getId()),
			siteId: $pipeline->getSiteId() > 0 ? $pipeline->getSiteId() : null,
		);

		return new JsonResponse(['replayedRunId' => $replay->getId(), 'runUuid' => $replay->getRunUuid()], Response::HTTP_ACCEPTED);
	}

	private function resolveScopedSiteId(Request $request): int
	{
		$scope = $request->query->getString('scope', '');
		if ('app' === $scope) {
			if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
				throw $this->createAccessDeniedException('App-global pipeline scope requires ROLE_SUPER_ADMIN.');
			}

			return 0;
		}
		if (SiteRegistry::hasCurrent()) {
			$siteId = (int) SiteRegistry::getCurrent()->getId();
			if ($siteId > 0) {
				return $siteId;
			}
		}
		if ($this->isGranted('ROLE_SUPER_ADMIN')) {
			return 0;
		}

		throw $this->createAccessDeniedException('An active site context is required.');
	}

	private function findScopedPipeline(int $id, Request $request): ?Pipeline
	{
		$pipeline = $this->entityManager->find(Pipeline::class, $id);
		if (null === $pipeline) {
			return null;
		}

		$allowedSiteId = $this->resolveScopedSiteId($request);
		if ($pipeline->getSiteId() !== $allowedSiteId && !($this->isGranted('ROLE_SUPER_ADMIN') && 0 === $pipeline->getSiteId())) {
			return null;
		}

		return $pipeline;
	}

	/**
	 * @param array<int, PipelineVersion> $versionsById
	 *
	 * @return array<string, mixed>
	 */
	private function serializePipeline(Pipeline $pipeline, bool $includeGraph, array $versionsById = []): array
	{
		$currentId = $pipeline->getCurrentVersionId();
		$draftId = $pipeline->getDraftVersionId();
		$current = null !== $currentId ? ($versionsById[$currentId] ?? $this->entityManager->find(PipelineVersion::class, $currentId)) : null;
		$draft = null !== $draftId ? ($versionsById[$draftId] ?? $this->entityManager->find(PipelineVersion::class, $draftId)) : null;
		$activeVersion = $draft ?? $current;

		$data = [
			'id' => $pipeline->getId(),
			'siteId' => $pipeline->getSiteId(),
			'slug' => $pipeline->getSlug(),
			'name' => $pipeline->getName(),
			'description' => $pipeline->getDescription(),
			'category' => $pipeline->getCategory(),
			'executionMode' => $pipeline->getExecutionMode(),
			'ownerType' => $pipeline->getOwnerType(),
			'ownerPlugin' => $pipeline->getOwnerPlugin() ?? 'core',
			'definitionKey' => $pipeline->getDefinitionKey(),
			'contextType' => $pipeline->getContextType(),
			'contextId' => $pipeline->getContextId(),
			'contextLink' => $this->contextLinkRegistry->resolve($pipeline->getSiteId(), $pipeline->getContextType(), $pipeline->getContextId()),
			'enabled' => $pipeline->isEnabled(),
			'locks' => [
				'deletable' => $pipeline->isDeletable(),
				'editable' => $pipeline->isEditable(),
				'disableable' => $pipeline->isDisableable(),
				'duplicatable' => $pipeline->isDuplicatable(),
			],
			'hasDraft' => null !== $draft,
			'currentVersionNumber' => $current?->getVersionNumber(),
			'draftVersionNumber' => $draft?->getVersionNumber(),
			'triggerKeys' => $activeVersion?->getTriggerKeys() ?? [],
			'actionKeys' => $activeVersion?->getActionKeys() ?? [],
			'updatedAt' => $pipeline->getUpdatedAt()->format(\DateTimeInterface::ATOM),
		];

		if ($includeGraph) {
			$data['graph'] = $activeVersion?->getGraphJson() ?? new PipelineGraph()->toArray();
		}

		return $data;
	}
}
