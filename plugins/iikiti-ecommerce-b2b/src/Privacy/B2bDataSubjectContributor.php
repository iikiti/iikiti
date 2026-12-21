<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Privacy;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Privacy\DataSubjectCategoryDescriptor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectErasureContext;
use iikiti\CMS\Privacy\DataSubjectErasureOutcome;
use iikiti\CMS\Privacy\DataSubjectErasureResult;
use iikiti\CMS\Privacy\DataSubjectExportContext;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\CMS\Privacy\RetentionAction;
use iikiti\CMS\Privacy\RetentionPruneResult;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;

final readonly class B2bDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-ecommerce-b2b.accounts';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?UserGroupMembershipService $groupMembershipService = null,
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
		return EcommerceB2bBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'B2B Accounts, Applications & RFQ Messages';
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 15;
	}

	#[\Override]
	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'ecommerce_b2b_accounts',
				label: 'B2B Memberships, Applications & RFQ Threads',
				description: 'Company member profiles, wholesale onboarding applications, and RFQ messages (financial invoice records retained separately).',
				defaultRetentionDays: 2555,
				minRetentionDays: 365,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'contract',
				supportsHardDelete: false,
				legalHoldDefault: true,
			),
		];
	}

	#[\Override]
	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectExportResult::empty(self::KEY, EcommerceB2bBundle::PLUGIN_SLUG);
		}

		$members = [];
		$messages = [];
		if ($subject->hasUserId()) {
			$membersTable = $this->tableNames->resolve('ecommerce_b2b_company_members');
			$mWhere = 'user_id = :uid';
			$mParams = ['uid' => $subject->userId];
			if ($context->siteId > 0) {
				$mWhere .= ' AND site_id = :siteId';
				$mParams['siteId'] = $context->siteId;
			}
			$members = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, site_id, company_id, role, status, created_at FROM %s WHERE %s ORDER BY id DESC LIMIT 100', $membersTable, $mWhere),
				$mParams,
			);

			$msgTable = $this->tableNames->resolve('ecommerce_b2b_rfq_messages');
			$rfqsTable = $this->tableNames->resolve('ecommerce_b2b_rfqs');
			$msgWhere = 'm.author_user_id = :uid AND m.is_internal = FALSE';
			$msgParams = ['uid' => $subject->userId];
			if ($context->siteId > 0) {
				$msgWhere .= ' AND r.site_id = :siteId';
				$msgParams['siteId'] = $context->siteId;
			}
			$messages = $this->connection->fetchAllAssociative(
				sprintf('SELECT m.id, m.rfq_id, m.author_side, m.body, m.created_at FROM %s m INNER JOIN %s r ON r.id = m.rfq_id WHERE %s ORDER BY m.id DESC LIMIT 200', $msgTable, $rfqsTable, $msgWhere),
				$msgParams,
			);
		}

		$appsTable = $this->tableNames->resolve('ecommerce_b2b_applications');
		[$aWhere, $aParams] = $this->buildApplicationMatch($subject, $context->siteId);
		$apps = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, company_name, contact_name, contact_email, phone, business_type, state, created_at FROM %s WHERE %s ORDER BY id DESC LIMIT 100', $appsTable, $aWhere),
			$aParams,
		);

		$total = \count($members) + \count($apps) + \count($messages);

		return new DataSubjectExportResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceB2bBundle::PLUGIN_SLUG,
			records: 0 === $total ? [] : [
				'company_memberships' => $members,
				'applications' => $apps,
				'rfq_messages' => $messages,
			],
			recordCount: $total,
		);
	}

	#[\Override]
	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		if (!$subject->hasUserId() && !$subject->hasEmail()) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceB2bBundle::PLUGIN_SLUG);
		}

		$affected = 0;
		$retained = 0;

		if ($subject->hasUserId()) {
			$membersTable = $this->tableNames->resolve('ecommerce_b2b_company_members');
			$mWhere = 'user_id = :uid';
			$mParams = ['uid' => $subject->userId];
			if ($context->siteId > 0) {
				$mWhere .= ' AND site_id = :siteId';
				$mParams['siteId'] = $context->siteId;
			}
			if (null !== $this->groupMembershipService) {
				/** @var list<int|string> $companyIds */
				$companyIds = $this->connection->fetchFirstColumn(
					sprintf('SELECT DISTINCT company_id FROM %s WHERE %s', $membersTable, $mWhere),
					$mParams,
				);
				foreach ($companyIds as $cid) {
					$this->groupMembershipService->reconcileSourceMemberships(
						UserGroupMembershipService::b2bCompanySourceKey((int) $cid),
						(int) $subject->userId,
						[],
						actorType: 'system',
						siteId: $context->siteId > 0 ? $context->siteId : null,
					);
				}
			}
			$affected += (int) $this->connection->executeStatement(
				sprintf("UPDATE %s SET status = 'disabled', updated_at = NOW()::timestamptz(0) WHERE %s", $membersTable, $mWhere),
				$mParams,
			);

			$msgTable = $this->tableNames->resolve('ecommerce_b2b_rfq_messages');
			$rfqsTable = $this->tableNames->resolve('ecommerce_b2b_rfqs');
			$msgSql = sprintf("UPDATE %s m SET body = '[redacted]' WHERE m.author_user_id = :uid", $msgTable);
			$msgParams = ['uid' => $subject->userId];
			if ($context->siteId > 0) {
				$msgSql .= sprintf(' AND EXISTS (SELECT 1 FROM %s r WHERE r.id = m.rfq_id AND r.site_id = :siteId)', $rfqsTable);
				$msgParams['siteId'] = $context->siteId;
			}
			$msgCount = (int) $this->connection->executeStatement($msgSql, $msgParams);
			$affected += $msgCount;
			$retained += $msgCount;
		}

		$appsTable = $this->tableNames->resolve('ecommerce_b2b_applications');
		[$aWhere, $aParams] = $this->buildApplicationMatch($subject, $context->siteId);
		$appCount = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s
				 SET contact_name = '[redacted]',
				     contact_email = CONCAT('redacted-', id, '@anonymized.invalid'),
				     phone = NULL,
				     tax_id = NULL,
				     notes = NULL,
				     applicant_user_id = NULL
				 WHERE %s",
				$appsTable,
				$aWhere,
			),
			$aParams,
		);
		$affected += $appCount;
		$retained += $appCount;

		if (0 === $affected) {
			return DataSubjectErasureResult::noData(self::KEY, EcommerceB2bBundle::PLUGIN_SLUG);
		}

		return new DataSubjectErasureResult(
			contributorKey: self::KEY,
			pluginSlug: EcommerceB2bBundle::PLUGIN_SLUG,
			outcome: $retained > 0 ? DataSubjectErasureOutcome::ANONYMIZED : DataSubjectErasureOutcome::ERASED,
			affectedCount: $affected,
			retainedCount: $retained,
			legalHoldReason: $retained > 0 ? 'B2B applications and RFQ audit messages retained with personal contact fields redacted.' : null,
		);
	}

	#[\Override]
	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		return new RetentionPruneResult(self::KEY, EcommerceB2bBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function buildApplicationMatch(DataSubjectIdentifier $subject, int $siteId): array
	{
		$or = [];
		$params = [];
		if ($subject->hasUserId()) {
			$or[] = 'applicant_user_id = :uid';
			$params['uid'] = $subject->userId;
		}
		if ($subject->hasEmail()) {
			$or[] = 'LOWER(contact_email) = :email';
			$params['email'] = $subject->email;
		}
		$where = '('.implode(' OR ', $or).')';
		if ($siteId > 0) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		return [$where, $params];
	}
}
