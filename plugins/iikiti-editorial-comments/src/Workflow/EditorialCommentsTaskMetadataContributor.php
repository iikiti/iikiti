<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Workflow;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\Publishing\ContentWorkflowSubjectResolver;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Workflow\Task\WorkflowTaskMetadataContributorInterface;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;

/**
 * Attaches open editorial review thread counts to `in_review` workflow tasks
 * in a single aggregate SQL query per site batch (zero N+1).
 */
final readonly class EditorialCommentsTaskMetadataContributor implements WorkflowTaskMetadataContributorInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private PluginActivationChecker $activationChecker,
	) {
	}

	#[\Override]
	public function contribute(array $tasks, User $actor): array
	{
		if ([] === $tasks) {
			return [];
		}

		$siteActiveCache = [];
		$objectIdsBySite = [];
		$taskRefs = [];

		foreach ($tasks as $task) {
			$taskId = $task->getId();
			$site = $task->getSite();
			$instance = $task->getInstance();
			if (null === $taskId || !$site instanceof Site || null === $site->getId()) {
				continue;
			}
			$siteId = (int) $site->getId();
			if (!array_key_exists($siteId, $siteActiveCache)) {
				$siteActiveCache[$siteId] = $this->activationChecker->isActiveForSite(EditorialCommentsBundle::PLUGIN_SLUG, $site);
			}
			if (!$siteActiveCache[$siteId]) {
				continue;
			}

			$contextId = $this->resolveContextId($instance->getSubjectType(), $instance->getSubjectId(), $instance->getContext());
			if ($contextId <= 0) {
				continue;
			}
			$objectIdsBySite[$siteId][$contextId] = $contextId;
			$taskRefs[] = ['taskId' => (int) $taskId, 'siteId' => $siteId, 'contextId' => $contextId];
		}

		if ([] === $taskRefs) {
			return [];
		}

		$table = $this->tableNames->resolve('editorial_comment_threads');
		$counts = [];
		foreach ($objectIdsBySite as $siteId => $idMap) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT context_id, COUNT(*) AS open_threads, COUNT(DISTINCT block_id) AS block_count
					 FROM %s
					 WHERE site_id = :siteId AND status = 'open' AND context_id IN (:contextIds)
					 GROUP BY context_id",
					$table,
				),
				[
					'siteId' => $siteId,
					'contextIds' => array_values($idMap),
				],
				[
					'contextIds' => ArrayParameterType::INTEGER,
				],
			);
			foreach ($rows as $row) {
				$counts[$siteId][(int) $row['context_id']] = [
					'openThreads' => (int) $row['open_threads'],
					'blockCount' => (int) $row['block_count'],
				];
			}
		}

		$result = [];
		foreach ($taskRefs as $ref) {
			$meta = $counts[$ref['siteId']][$ref['contextId']] ?? null;
			if (null !== $meta && $meta['openThreads'] > 0) {
				$result[$ref['taskId']] = ['editorialComments' => $meta];
			}
		}

		return $result;
	}

	/**
	 * Parses numeric target ID from workflow subjects such as `"page:42"`,
	 * `"template:7"`, or plain integer strings.
	 *
	 * @param array<string, mixed> $context
	 */
	private function resolveContextId(?string $subjectType, ?string $subjectId, array $context): int
	{
		if (null !== $subjectId) {
			$trimmed = trim($subjectId);
			if (ContentWorkflowSubjectResolver::KEY === $subjectType && str_contains($trimmed, ':')) {
				[, $rawId] = explode(':', $trimmed, 2);
				if (ctype_digit($rawId)) {
					return (int) $rawId;
				}
			} elseif (ctype_digit($trimmed)) {
				return (int) $trimmed;
			} elseif (str_contains($trimmed, ':')) {
				[, $rawId] = explode(':', $trimmed, 2);
				if (ctype_digit($rawId)) {
					return (int) $rawId;
				}
			}
		}

		$ctxId = $context['objectId'] ?? null;

		return is_int($ctxId) || (is_string($ctxId) && ctype_digit($ctxId)) ? (int) $ctxId : 0;
	}
}
