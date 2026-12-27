<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Transfer\ChangeSet\ChangeAction;
use iikiti\CMS\Transfer\ChangeSet\ChangeSet;
use iikiti\CMS\Transfer\ChangeSet\ChangeSetPlanner;
use iikiti\CMS\Transfer\Config\ConfigItem;

/**
 * Policy guardrails and orchestration helpers for single- and bi-directional
 * automatic sync (GitOps exclusion, inbound/outbound peer scoping, CAS
 * `base_hash`, converge-on-equal-hash, and circuit breakers).
 */
final class AutoSyncOrchestrator
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SyncTombstoneManager $tombstones,
		private readonly SyncConflictManager $conflicts,
		private readonly ChangeSetPlanner $planner,
		private readonly ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * Fails closed if any resource type in a sync policy is already owned by GitOps.
	 *
	 * @param list<string> $policyTypes
	 * @param list<string> $gitOpsOwnedTypes
	 */
	public function assertNoGitOpsOverlap(array $policyTypes, array $gitOpsOwnedTypes): void
	{
		$overlap = array_values(array_intersect($policyTypes, $gitOpsOwnedTypes));
		if ([] !== $overlap) {
			throw new \InvalidArgumentException(sprintf('Sync policy cannot manage GitOps-owned resource type(s): %s.', implode(', ', $overlap)));
		}
	}

	/**
	 * Enforces circuit breakers BEFORE writing any item.
	 *
	 * @return array{tripped: bool, reason: string}
	 */
	public function checkCircuitBreaker(ChangeSet $changeSet, int $maxChangesPerRun = 500, int $maxDeletesPerRun = 25): array
	{
		$actionable = $changeSet->actionable();
		$deletes = array_filter($actionable, static fn ($i): bool => ChangeAction::DELETE === $i->action);

		if (count($actionable) > $maxChangesPerRun) {
			return [
				'tripped' => true,
				'reason' => sprintf('Planned %d changes, exceeding max_changes_per_run (%d).', count($actionable), $maxChangesPerRun),
			];
		}

		if (count($deletes) > $maxDeletesPerRun) {
			return [
				'tripped' => true,
				'reason' => sprintf('Planned %d deletes, exceeding max_deletes_per_run (%d).', count($deletes), $maxDeletesPerRun),
			];
		}

		return ['tripped' => false, 'reason' => ''];
	}

	/**
	 * Evaluates an inbound push item using compare-and-swap (`base_hash`) and
	 * converge-on-equal-hash semantics.
	 *
	 * @return 'apply'|'converged'|'skip_deleted'|'conflict'
	 */
	public function evaluateInboundItem(
		ConfigItem $incoming,
		?string $currentLocalHash,
		?string $baseHash,
	): string {
		// Resurrection guard: never allow incoming sync item to silently recreate a deleted UUID.
		$tombstoneStatus = $this->tombstones->checkResurrection($incoming->type, $incoming->key, $incoming->hash);
		if ('skip_deleted' === $tombstoneStatus) {
			return 'skip_deleted';
		}
		if ('conflict' === $tombstoneStatus) {
			return 'conflict';
		}

		// Converge-on-equal-hash: identical content never raises a conflict.
		if (null !== $currentLocalHash && hash_equals($currentLocalHash, $incoming->hash)) {
			return 'converged';
		}

		// New item (no local row) can apply cleanly.
		if (null === $currentLocalHash) {
			return 'apply';
		}

		// CAS check: apply only if remote current hash still matches sender's base_hash.
		if (null !== $baseHash && hash_equals($currentLocalHash, $baseHash)) {
			return 'apply';
		}

		return 'conflict';
	}

	/**
	 * Enforces inbound/outbound peer scoping: every item must match the policy's
	 * enabled `resource_types` and `site_uuid` (if site-scoped).
	 *
	 * @param array{enabled: bool, accepts_inbound_push?: bool, resource_types: list<string>, site_uuid?: ?string} $policy
	 */
	public function isItemAuthorizedByPolicy(array $policy, ConfigItem $item, bool $isInboundPush): bool
	{
		if (!$policy['enabled']) {
			return false;
		}
		if ($isInboundPush && !($policy['accepts_inbound_push'] ?? false)) {
			return false;
		}
		if (!in_array($item->type, $policy['resource_types'], true)) {
			return false;
		}
		$policySite = $policy['site_uuid'] ?? null;
		if (null !== $policySite && '' !== $policySite && strtolower($policySite) !== strtolower($item->siteKey)) {
			return false;
		}

		return true;
	}

	public function pausePolicy(int $policyId, string $reason): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$this->connection->executeStatement(
			'UPDATE '.$this->tableNames->resolve('sync_policies').' SET enabled = FALSE, paused_reason = :reason, updated_at = :now WHERE id = :id',
			['id' => $policyId, 'reason' => $reason, 'now' => $now],
		);

		$this->auditRecorder?->record(
			sprintf('Paused sync policy #%d: %s', $policyId, $reason),
			'sync_policy_change',
			'sync_policies',
			$policyId,
			null,
			['enabled' => false, 'paused_reason' => $reason],
			[],
			null,
			'system',
		);
	}
}
