<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManagerInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Workflow\ContentStalenessWorkflowProvider;

/**
 * Evaluates live site content against review-cadence policies (including
 * pre-existing live content without a `content_health_review_states` row via
 * LEFT JOIN) and creates durable Workflow Task Inbox review instances.
 */
final readonly class ContentStalenessEvaluator
{
	private const BATCH_LIMIT = 200;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private ContentStalenessPolicyResolver $policyResolver,
		private WorkflowInstanceManagerInterface $workflowInstances,
		private AuditRecorder $audit,
	) {
	}

	/**
	 * @return array{evaluated: int, overdue: int, tasksCreated: int}
	 */
	public function evaluateSite(int $siteId, bool $dryRun = false): array
	{
		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return ['evaluated' => 0, 'overdue' => 0, 'tasksCreated' => 0];
		}

		$cfg = $this->settings->forSite($site);
		$policies = $this->entityManager->getRepository(ContentHealthReviewPolicy::class)->findBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (0 === $cfg['default_review_cadence_days'] && [] === $policies) {
			return ['evaluated' => 0, 'overdue' => 0, 'tasksCreated' => 0];
		}

		$version = $this->resolveWorkflowVersion();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$conn = $this->entityManager->getConnection();
		$sql = $this->tableNames->qualifySql(
			'SELECT cps.object_id, cps.object_type, cps.published_at, cps.created_at, o.page_path, '.
			'rs.id AS review_state_id, rs.active_workflow_instance_id, rs.last_reviewed_at, rs.next_review_due_at, rs.last_review_outcome '.
			'FROM content_publishing_states cps '.
			'LEFT JOIN objects o ON o.id = cps.object_id AND o.site_id = cps.site_id '.
			'LEFT JOIN content_health_review_states rs ON rs.site_id = cps.site_id AND rs.object_type = cps.object_type AND rs.object_id = cps.object_id '.
			'WHERE cps.site_id = :siteId AND cps.is_live = TRUE '.
			'AND rs.active_workflow_instance_id IS NULL '.
			'AND (rs.cadence_override_days IS NULL OR rs.cadence_override_days > 0) '.
			'ORDER BY COALESCE(rs.next_review_due_at, cps.published_at, cps.created_at) ASC '.
			'LIMIT :limit',
		);

		$rows = $conn->fetchAllAssociative($sql, ['siteId' => $siteId, 'limit' => self::BATCH_LIMIT], ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]);

		// Batch-load existing ContentHealthReviewState rows to avoid N+1 queries
		$stateIds = [];
		foreach ($rows as $row) {
			if (isset($row['review_state_id']) && is_numeric($row['review_state_id'])) {
				$stateIds[] = (int) $row['review_state_id'];
			}
		}
		$stateMap = [];
		if ([] !== $stateIds) {
			foreach ($this->entityManager->getRepository(ContentHealthReviewState::class)->findBy(['id' => $stateIds]) as $st) {
				if (null !== $st->getId()) {
					$stateMap[$st->getId()] = $st;
				}
			}
		}

		$evaluated = 0;
		$overdue = 0;
		$tasksCreated = 0;

		foreach ($rows as $row) {
			++$evaluated;
			$objectId = (int) $row['object_id'];
			$objectType = strtolower((string) $row['object_type']);
			$path = is_string($row['page_path'] ?? null) ? $row['page_path'] : null;

			$stateId = isset($row['review_state_id']) && is_numeric($row['review_state_id']) ? (int) $row['review_state_id'] : null;
			$state = null !== $stateId ? ($stateMap[$stateId] ?? null) : null;

			$resolved = $this->policyResolver->resolve(
				$objectType,
				$path,
				$state instanceof ContentHealthReviewState ? $state : null,
				$policies,
				$cfg['default_review_cadence_days'],
				$cfg['default_review_assignee_role'],
			);
			if ($resolved['cadenceDays'] <= 0) {
				continue;
			}

			$dueAt = $this->computeEffectiveDueAt($row, $resolved['cadenceDays']);
			if (null === $dueAt || $dueAt > $now) {
				continue;
			}

			++$overdue;
			if ($dryRun || null === $version) {
				continue;
			}

			$idempotencyKey = sprintf('content-health:staleness:%d:%s:%d:%s', $siteId, $objectType, $objectId, $dueAt->format('Y-m-d'));
			$instance = $this->workflowInstances->start(
				version: $version,
				site: $site,
				subjectType: $objectType,
				subjectId: $objectId,
				context: [
					'cadenceDays' => $resolved['cadenceDays'],
					'assigneeRoleKey' => $resolved['assigneeRoleKey'],
					'assigneeUserId' => $resolved['assigneeUserId'],
					'dueAt' => $dueAt->format(\DateTimeInterface::ATOM),
				],
				actor: null,
				idempotencyKey: $idempotencyKey,
			);

			if ('active' === $instance->getExecutionState() && null !== $instance->getId()) {
				if (!$state instanceof ContentHealthReviewState) {
					$state = new ContentHealthReviewState($siteId, $objectType, $objectId);
					$this->entityManager->persist($state);
				}
				$state->setNextReviewDueAt($dueAt)->
					setActiveWorkflowInstanceId((int) $instance->getId());
				++$tasksCreated;

				$this->audit->record(
					action: 'health_review_create',
					summary: sprintf('Created staleness review task for %s #%d (due %s)', $objectType, $objectId, $dueAt->format('Y-m-d')),
					objectType: $objectType,
					objectId: $objectId,
					details: ['workflowInstanceId' => (int) $instance->getId(), 'cadenceDays' => $resolved['cadenceDays']],
					siteId: $siteId,
					actorType: 'system',
				);
			}
		}

		if (!$dryRun) {
			$this->entityManager->flush();
		}

		return ['evaluated' => $evaluated, 'overdue' => $overdue, 'tasksCreated' => $tasksCreated];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function computeEffectiveDueAt(array $row, int $cadenceDays): ?\DateTimeImmutable
	{
		if ('update_requested' === ($row['last_review_outcome'] ?? null) && is_string($row['next_review_due_at'] ?? null) && '' !== $row['next_review_due_at']) {
			return new \DateTimeImmutable($row['next_review_due_at']);
		}

		$baselineRaw = $row['last_reviewed_at'] ?? $row['published_at'] ?? $row['created_at'] ?? null;
		if (!is_string($baselineRaw) || '' === $baselineRaw) {
			return null;
		}

		return new \DateTimeImmutable($baselineRaw)->modify(sprintf('+%d days', $cadenceDays));
	}

	private function resolveWorkflowVersion(): ?WorkflowDefinitionVersion
	{
		$def = $this->entityManager->getRepository(WorkflowDefinition::class)->findOneBy([
			'key' => ContentStalenessWorkflowProvider::WORKFLOW_KEY,
		]);
		if (!$def instanceof WorkflowDefinition) {
			return null;
		}

		return $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy(
			['definition' => $def],
			['version' => 'DESC'],
		);
	}
}
