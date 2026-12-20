<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;

/**
 * Enforces pre-delete / pre-unpublish / pre-disable `409 Conflict` guards
 * against live inbound references and audits explicit `?force=1` overrides.
 *
 * Always invoke AFTER authentication, permission, sudo, and lock checks.
 */
final class ImpactGuardService
{
	public function __construct(
		private readonly EntityImpactAnalyzer $analyzer,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	public function assertCanProceed(
		string $targetType,
		string $targetId,
		string $action,
		int $siteId,
		bool $force,
		?User $actor = null,
		bool $crossSiteAdmin = false,
	): ImpactReport {
		$report = $this->analyzer->analyze(
			$targetType,
			$targetId,
			$action,
			$siteId,
			$crossSiteAdmin,
			limit: 50,
			offset: 0,
		);

		if (!$report->blocking) {
			return $report;
		}

		if (!$force) {
			throw new EntityImpactConflictException($report);
		}

		$numericId = ctype_digit($report->targetId) ? (int) $report->targetId : null;
		$this->auditRecorder->record(
			summary: sprintf(
				'Forced %s on %s #%s overriding %d live reference(s).',
				$report->action,
				$report->targetType,
				$report->targetId,
				$report->liveCount,
			),
			action: 'impact_override_confirmed',
			objectType: $report->targetType,
			objectId: $numericId,
			details: [
				'action' => $report->action,
				'targetType' => $report->targetType,
				'targetId' => $report->targetId,
				'liveCount' => $report->liveCount,
				'draftCount' => $report->draftCount,
				'totalCount' => $report->totalCount,
				'crossSiteAdmin' => $crossSiteAdmin,
			],
			siteId: $siteId,
		);

		return $report;
	}
}
