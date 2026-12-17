<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy\Contributor;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RevisionAuthorRedactor;
use iikiti\CMS\Content\Revision\RevisionAuthorRedactorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\ErasureStrategy;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\CMS\Security\UserDeactivationService;
use iikiti\CMS\Settings\SettingsManager;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Core data subject contributor for {@see User} accounts, site registrations,
 * group memberships, active API token metadata, editor locks, and revision authorship.
 */
final readonly class UserDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'core.user';

	/**
	 * @param iterable<RevisionAuthorRedactorInterface> $pluginRevisionRedactors
	 */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private UserDeactivationService $userDeactivationService,
		private RevisionAuthorRedactor $revisionAuthorRedactor,
		private ?SettingsManager $settingsManager = null,
		#[AutowireIterator('iikiti.cms.revision_author_redactor')]
		private iterable $pluginRevisionRedactors = [],
	) {
	}

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'core';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Core User Accounts & Registrations';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return -100;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'user_account',
				label: 'User Account & Profile',
				description: 'Registered CMS user profile, email addresses, preferences, roles, and group memberships.',
				defaultRetentionDays: null,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'contract',
				supportsHardDelete: true,
				legalHoldDefault: false,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (!$subject->hasUserId()) {
			return DataSubjectExportResult::empty(self::KEY, 'core');
		}

		$user = $this->entityManager->find(User::class, $subject->userId);
		if (!$user instanceof User || null === $user->getId()) {
			return DataSubjectExportResult::empty(self::KEY, 'core');
		}

		$userId = (int) $user->getId();
		$siteId = $context->siteId;

		$rolesProp = $user->getProperties()->get('roles')?->getValue();
		$rolesBySite = \is_array($rolesProp) ? $rolesProp : [];
		if ($siteId > 0) {
			$scopedRoles = isset($rolesBySite[$siteId]) ? [(string) $siteId => $rolesBySite[$siteId]] : [];
		} else {
			$scopedRoles = $rolesBySite;
		}

		$rawPrefs = $user->getProperties()->get('preferences')?->getValue();
		$prefs = \is_array($rawPrefs) ? $rawPrefs : [];
		unset($prefs['mfa']);

		$membershipsTable = $this->tableNames->resolve('user_group_memberships');
		$objectsTable = $this->tableNames->resolve('objects');
		if ($siteId > 0) {
			$memberships = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT m.group_id, m.source_key, m.created_at
					 FROM %s m
					 INNER JOIN %s g ON g.id = m.group_id AND g.site_id = :sid
					 WHERE m.user_id = :uid
					 ORDER BY m.group_id ASC',
					$membershipsTable,
					$objectsTable,
				),
				['uid' => $userId, 'sid' => $siteId],
			);
			$tokens = [];
		} else {
			$memberships = $this->connection->fetchAllAssociative(
				sprintf('SELECT group_id, source_key, created_at FROM %s WHERE user_id = :uid ORDER BY group_id ASC', $membershipsTable),
				['uid' => $userId],
			);
			$tokens = $this->connection->fetchAllAssociative(
				sprintf("SELECT id, created_date, expires_at FROM %s WHERE type = 'apitoken' AND api_token_user_id = :uid ORDER BY id ASC LIMIT 200", $objectsTable),
				['uid' => $userId],
			);
		}

		$profile = [
			'id' => $userId,
			'username' => $user->getUsername(),
			'emails' => $user->getEmails() ?? [],
			'accountStatus' => $user->getAccountStatus(),
			'createdDate' => $user->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			'lastLoginAt' => $user->getLastLoginAt()?->format(\DateTimeInterface::ATOM),
			'preferences' => $prefs,
			'roles' => $scopedRoles,
		];

		$records = [
			'user_profile' => [$profile],
			'group_memberships' => $memberships,
			'api_tokens_metadata' => $tokens,
		];

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: 'core',
			records: $records,
			recordCount: 1 + \count($memberships) + \count($tokens),
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'core');
		}

		$user = $this->entityManager->find(User::class, $subject->userId);
		if (!$user instanceof User || null === $user->getId()) {
			return DataSubjectErasureResult::noData(self::KEY, 'core');
		}

		$userId = (int) $user->getId();
		$siteId = $context->siteId;

		// Multi-tenant isolation: a site-scoped DSAR (siteId > 0) NEVER deactivates,
		// anonymizes, or deletes the global User entity; it only strips that site's
		// roles and site-scoped locks. Global User erasure requires siteId === 0 (ROLE_SUPER_ADMIN).
		if ($siteId > 0) {
			$stripped = $this->stripSiteRegistrationOnly($user, $siteId);

			return new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: 'core',
				outcome: $stripped ? DataSubjectErasureOutcome::ANONYMIZED : DataSubjectErasureOutcome::NO_DATA,
				affectedCount: $stripped ? 1 : 0,
				details: [
					'mode' => 'site_registration_stripped',
					'site_id' => $siteId,
					'global_user_preserved' => true,
				],
			);
		}

		if ($this->userDeactivationService->isLastActiveSuperAdmin($user)) {
			return new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: 'core',
				outcome: DataSubjectErasureOutcome::BLOCKED,
				affectedCount: 0,
				retainedCount: 1,
				blockingReason: 'Cannot erase the last active ROLE_SUPER_ADMIN or ROLE_SYSTEM account.',
			);
		}

		if (ErasureStrategy::DELETE === $context->strategy) {
			$blocker = $this->findHardDeleteBlocker($userId);
			if (null !== $blocker) {
				return new DataSubjectErasureResult(
					contributorKey: self::KEY,
					pluginSlug: 'core',
					outcome: DataSubjectErasureOutcome::BLOCKED,
					affectedCount: 0,
					retainedCount: 1,
					blockingReason: $blocker,
					details: ['recommended_strategy' => ErasureStrategy::ANONYMIZE->value],
				);
			}
		}

		// Deactivate and revoke active sessions + API tokens before scrubbing.
		if ($user->isActive()) {
			$this->userDeactivationService->deactivate($user, 'dsar_erasure', siteIdForAudit: $siteId, actorType: 'system');
		} else {
			$this->userDeactivationService->revokeSessions($user, 'dsar_erasure', siteIdForAudit: $siteId, actorType: 'system');
		}

		$this->cleanupOperationalReferences($userId);
		$this->redactAllRevisionAuthorship($userId);

		if (ErasureStrategy::DELETE === $context->strategy) {
			$this->entityManager->remove($user);
			$this->entityManager->flush();

			return new DataSubjectErasureResult(
				contributorKey: self::KEY,
				pluginSlug: 'core',
				outcome: DataSubjectErasureOutcome::ERASED,
				affectedCount: 1,
				details: ['mode' => 'hard_deleted'],
			);
		}

		// Default: anonymize in place preserving referential integrity.
		$this->setOrReplaceProperty($user, 'username', sprintf('anonymized-user-%d', $userId));
		$this->setOrReplaceProperty($user, 'emails', []);
		$this->setOrReplaceProperty($user, 'password', '');
		$this->setOrReplaceProperty($user, 'preferences', []);
		$this->setOrReplaceProperty($user, 'roles', []);
		$this->setOrReplaceProperty($user, User::LAST_LOGIN_AT_KEY, null);
		$this->entityManager->flush();

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: 'core',
			outcome: DataSubjectErasureOutcome::ANONYMIZED,
			affectedCount: 1,
			details: ['mode' => 'anonymized_in_place'],
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		// Active user accounts are never auto-pruned by age alone.
		return new RetentionPruneResult(self::KEY, 'core', $categoryKey, 0, 0, $dryRun);
	}

	private function stripSiteRegistrationOnly(User $user, int $siteId): bool
	{
		$rolesProp = $user->getProperties()->get('roles');
		$rolesValue = $rolesProp?->getValue();
		$changed = false;
		if (\is_array($rolesValue) && isset($rolesValue[$siteId])) {
			unset($rolesValue[$siteId]);
			$this->setOrReplaceProperty($user, 'roles', $rolesValue);
			$changed = true;
		}

		$locksTable = $this->tableNames->resolve('editor_locks');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE holder_user_id = :uid AND site_id = :sid', $locksTable),
			['uid' => (int) $user->getId(), 'sid' => $siteId],
		);

		if ($changed) {
			$this->entityManager->flush();
		}

		return $changed;
	}

	private function findHardDeleteBlocker(int $userId): ?string
	{
		$tasksTable = $this->tableNames->resolve('workflow_tasks');
		$assignedTasks = (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s WHERE assignee_user_id = :uid', $tasksTable),
			['uid' => $userId],
		);
		if ($assignedTasks > 0) {
			return sprintf('User has %d user-assigned workflow task(s) with ON DELETE RESTRICT; use anonymize strategy instead.', $assignedTasks);
		}

		$subsTable = $this->tableNames->resolve('ecommerce_subscriptions');
		if ($this->tableExists('ecommerce_subscriptions')) {
			$subCount = (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE user_id = :uid', $subsTable),
				['uid' => $userId],
			);
			if ($subCount > 0) {
				return sprintf('User has %d ecommerce subscription record(s) with ON DELETE RESTRICT; use anonymize strategy instead.', $subCount);
			}
		}

		return null;
	}

	private function cleanupOperationalReferences(int $userId): void
	{
		$membershipsTable = $this->tableNames->resolve('user_group_memberships');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE user_id = :uid', $membershipsTable),
			['uid' => $userId],
		);

		$locksTable = $this->tableNames->resolve('editor_locks');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE holder_user_id = :uid', $locksTable),
			['uid' => $userId],
		);

		$tasksTable = $this->tableNames->resolve('workflow_tasks');
		// Safe to unclaim role-assigned tasks and reset status to 'open' so they are not stranded.
		$this->connection->executeStatement(
			sprintf("UPDATE %s SET claimed_by_user_id = NULL, status = CASE WHEN status = 'claimed' THEN 'open' ELSE status END, updated_at = NOW() WHERE claimed_by_user_id = :uid", $tasksTable),
			['uid' => $userId],
		);
		// Cancel open user-assigned tasks while preserving the exact-one-assignee invariant.
		$this->connection->executeStatement(
			sprintf("UPDATE %s SET status = 'cancelled', updated_at = NOW() WHERE assignee_user_id = :uid AND status IN ('open', 'pending', 'claimed')", $tasksTable),
			['uid' => $userId],
		);
	}

	private function redactAllRevisionAuthorship(int $userId): void
	{
		$this->revisionAuthorRedactor->redact($userId);
		$this->settingsManager?->redactAuthor($userId);
		foreach ($this->pluginRevisionRedactors as $pluginRedactor) {
			$pluginRedactor->redactAuthor($userId);
		}
	}

	private function setOrReplaceProperty(User $user, string $name, mixed $value): void
	{
		$prop = $user->getProperties()->get($name);
		if (!$prop instanceof ObjectProperty) {
			$prop = new ObjectProperty();
			$prop->setName($name);
			$prop->setObject($user);
			$user->getProperties()->set($name, $prop);
		}
		$prop->setValue($value);
	}

	private function tableExists(string $unqualifiedName): bool
	{
		$schema = $_ENV['DB_SCHEMA'] ?? $_SERVER['DB_SCHEMA'] ?? getenv('DB_SCHEMA');
		$schemaName = \is_string($schema) && '' !== trim($schema) ? trim($schema) : 'public';

		return false !== $this->connection->fetchOne(
			'SELECT 1 FROM information_schema.tables WHERE table_schema = :schema AND table_name = :name LIMIT 1',
			['schema' => $schemaName, 'name' => $unqualifiedName],
		);
	}
}
