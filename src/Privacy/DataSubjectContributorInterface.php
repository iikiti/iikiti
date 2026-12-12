<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by core subsystems and plugins that store personal data so the
 * DSAR Orchestrator and Retention Policy engine can export, anonymize/erase,
 * and auto-prune personal data uniformly with full AuditRecorder proof.
 */
#[AutoconfigureTag('iikiti.privacy.data_subject_contributor')]
interface DataSubjectContributorInterface
{
	/**
	 * Globally unique contributor key (e.g. `core.user`, `iikiti-forms.submissions`).
	 * Must match `/^[a-z0-9][a-z0-9._-]{1,119}$/D`.
	 */
	public function getContributorKey(): string;

	/**
	 * Owning plugin slug, or `'core'` for core CMS contributors.
	 */
	public function getPluginSlug(): string;

	public function getLabel(): string;

	/**
	 * Higher priority runs first. Default `0`; `core.user` uses `-100` and
	 * `core.audit_log` uses `-200` so plugin lookups succeed before the User
	 * record is anonymized/deleted and audit entries are redacted last.
	 */
	public function getExecutionPriority(): int;

	/**
	 * @return list<DataSubjectCategoryDescriptor>
	 */
	public function getDataCategories(): array;

	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult;

	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult;

	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult;
}
