<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Privacy;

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
use iikiti\Extension\Communications\Mail\HubEmailSender;
use iikiti\Extension\Communications\Service\EmailHasher;

final readonly class CommunicationsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-communications.subscribers';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EmailHasher $emailHasher,
	) {
	}

	public function getContributorKey(): string
	{
		return self::KEY;
	}

	public function getPluginSlug(): string
	{
		return HubEmailSender::PLUGIN_SLUG;
	}

	public function getLabel(): string
	{
		return 'Email Subscriptions & Delivery Logs';
	}

	public function getExecutionPriority(): int
	{
		return 0;
	}

	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: 'communications_subscriptions',
				label: 'Email Subscriptions & Consent Proofs',
				description: 'Subscriber records, list memberships, and double-opt-in consent proofs.',
				defaultRetentionDays: 3650,
				minRetentionDays: 30,
				maxRetentionDays: 3650,
				defaultAction: RetentionAction::DELETE,
				legalBasis: 'Consent (GDPR Art. 6(1)(a))',
			),
			new DataSubjectCategoryDescriptor(
				categoryKey: 'communications_delivery_logs',
				label: 'Email Delivery & Event Logs',
				description: 'Transactional and marketing delivery logs and bounce/complaint events.',
				defaultRetentionDays: 90,
				minRetentionDays: 7,
				maxRetentionDays: 730,
				defaultAction: RetentionAction::ANONYMIZE,
				legalBasis: 'Legitimate interest / delivery reliability (GDPR Art. 6(1)(f))',
			),
		];
	}

	public function exportSubjectData(DataSubjectIdentifier $subject, DataSubjectExportContext $context): DataSubjectExportResult
	{
		$email = $subject->email;
		if (null === $email || '' === trim($email)) {
			return new DataSubjectExportResult(self::KEY, HubEmailSender::PLUGIN_SLUG, []);
		}

		$hash = $this->emailHasher->hash($email);
		$subTable = $this->tableNames->resolve('comm_subscribers');
		$memTable = $this->tableNames->resolve('comm_list_memberships');
		$msgTable = $this->tableNames->resolve('comm_messages');

		$siteFilter = $subject->siteId > 0 ? ' AND site_id = :siteId' : '';
		$params = $subject->siteId > 0 ? ['hash' => $hash, 'siteId' => $subject->siteId] : ['hash' => $hash];

		$subs = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, email, status, locale, created_at FROM %s WHERE email_hash = :hash%s', $subTable, $siteFilter),
			$params,
		);
		$subIds = array_map(static fn (array $r): int => (int) $r['id'], $subs);
		$memberships = [] !== $subIds ?
			$this->connection->fetchAllAssociative(
				sprintf('SELECT list_id, status, consent_version, tracking_consented, source, requested_at, confirmed_at, unsubscribed_at FROM %s WHERE subscriber_id = ANY(:ids)', $memTable),
				['ids' => '{'.implode(',', $subIds).'}'],
			) :
			[];
		$messages = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, sender_key, category, status, queued_at, sent_at FROM %s WHERE recipient_hash = :hash%s', $msgTable, $siteFilter),
			$params,
		);

		return new DataSubjectExportResult(self::KEY, HubEmailSender::PLUGIN_SLUG, [
			'subscribers' => $subs,
			'memberships' => $memberships,
			'messages' => $messages,
		]);
	}

	public function eraseSubjectData(DataSubjectIdentifier $subject, DataSubjectErasureContext $context): DataSubjectErasureResult
	{
		$email = $subject->email;
		if (null === $email || '' === trim($email)) {
			return new DataSubjectErasureResult(self::KEY, HubEmailSender::PLUGIN_SLUG, DataSubjectErasureOutcome::NO_DATA);
		}

		$hash = $this->emailHasher->hash($email);
		$subTable = $this->tableNames->resolve('comm_subscribers');
		$msgTable = $this->tableNames->resolve('comm_messages');
		$supTable = $this->tableNames->resolve('comm_suppressions');

		$siteFilter = $subject->siteId > 0 ? ' AND site_id = :siteId' : '';
		$params = $subject->siteId > 0 ? ['hash' => $hash, 'siteId' => $subject->siteId] : ['hash' => $hash];

		$deleted = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE email_hash = :hash%s', $subTable, $siteFilter),
			$params,
		);
		$anonymized = (int) $this->connection->executeStatement(
			sprintf("UPDATE %s SET recipient = '[erased]', subject = NULL, recipients_json = NULL, payload_encrypted = NULL, payload_expires_at = NULL, error = NULL WHERE recipient_hash = :hash%s", $msgTable, $siteFilter),
			$params,
		);

		// Also scrub secondary recipients from multi-recipient messages containing this email address.
		$secondaryRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, recipients_json FROM %s WHERE recipients_json IS NOT NULL AND recipients_json::text ILIKE :needle%s',
				$msgTable,
				$siteFilter,
			),
			array_merge($params, ['needle' => '%'.strtolower(trim($email)).'%']),
		);
		$affectedSiteIds = [];
		if ($subject->siteId > 0) {
			$affectedSiteIds[$subject->siteId] = true;
		}
		foreach ($secondaryRows as $row) {
			$affectedSiteIds[(int) $row['site_id']] = true;
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET subject = NULL, recipients_json = NULL, payload_encrypted = NULL, payload_expires_at = NULL, error = NULL WHERE id = :id', $msgTable),
				['id' => (int) $row['id']],
			);
			++$anonymized;
		}

		// Collect site IDs from erased subscriber rows so global erasure also inserts suppression markers.
		if ($subject->siteId <= 0) {
			$subSites = $this->connection->fetchFirstColumn(
				sprintf('SELECT DISTINCT site_id FROM %s WHERE recipient_hash = :hash', $msgTable),
				['hash' => $hash],
			);
			foreach ($subSites as $sid) {
				if ((int) $sid > 0) {
					$affectedSiteIds[(int) $sid] = true;
				}
			}
		}

		// Retain email-hash suppression so erased subjects are never re-mailed.
		foreach (array_keys($affectedSiteIds) as $sid) {
			$this->connection->executeStatement(
				sprintf(
					"INSERT INTO %s (site_id, email_hash, reason, source, created_at) VALUES (:siteId, :hash, 'dsar_erasure', 'dsar', NOW())
					 ON CONFLICT (site_id, email_hash) DO NOTHING",
					$supTable,
				),
				['siteId' => $sid, 'hash' => $hash],
			);
		}

		$outcome = ($deleted + $anonymized) > 0 ? DataSubjectErasureOutcome::ERASED : DataSubjectErasureOutcome::NO_DATA;

		return new DataSubjectErasureResult(self::KEY, HubEmailSender::PLUGIN_SLUG, $outcome, affectedCount: $deleted + $anonymized, details: ['deleted' => $deleted, 'anonymized' => $anonymized]);
	}

	public function pruneExpiredData(string $categoryKey, \DateTimeImmutable $cutoff, ?int $siteId = null, bool $dryRun = false): RetentionPruneResult
	{
		if ('communications_delivery_logs' !== $categoryKey) {
			return new RetentionPruneResult(self::KEY, HubEmailSender::PLUGIN_SLUG, $categoryKey, 0, 0, dryRun: $dryRun);
		}

		$msgTable = $this->tableNames->resolve('comm_messages');
		$whTable = $this->tableNames->resolve('comm_webhook_events');
		$cutoffStr = $cutoff->format('Y-m-d H:i:sP');
		$siteFilter = (null !== $siteId && $siteId > 0) ? ' AND site_id = :siteId' : '';
		$params = (null !== $siteId && $siteId > 0) ? ['cutoff' => $cutoffStr, 'siteId' => $siteId] : ['cutoff' => $cutoffStr];

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE queued_at < :cutoff%s', $msgTable, $siteFilter),
				$params,
			);

			return new RetentionPruneResult(self::KEY, HubEmailSender::PLUGIN_SLUG, $categoryKey, $count, 0, dryRun: true);
		}

		$deletedMsgs = (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE queued_at < :cutoff%s', $msgTable, $siteFilter),
			$params,
		);
		if (null === $siteId) {
			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE received_at < :cutoff', $whTable),
				['cutoff' => $cutoffStr],
			);
		}

		$this->pruneExpiredMessageCopies($siteId, $dryRun);

		return new RetentionPruneResult(self::KEY, HubEmailSender::PLUGIN_SLUG, $categoryKey, $deletedMsgs, 0, dryRun: false);
	}

	/**
	 * Nulls out expired encrypted email copies independently of the longer delivery log retention window.
	 */
	public function pruneExpiredMessageCopies(?int $siteId = null, bool $dryRun = false): int
	{
		$msgTable = $this->tableNames->resolve('comm_messages');
		$siteFilter = (null !== $siteId && $siteId > 0) ? ' AND site_id = :siteId' : '';
		$params = (null !== $siteId && $siteId > 0) ? ['siteId' => $siteId] : [];

		if ($dryRun) {
			return (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s WHERE payload_encrypted IS NOT NULL AND payload_expires_at < NOW()%s', $msgTable, $siteFilter),
				$params,
			);
		}

		return (int) $this->connection->executeStatement(
			sprintf('UPDATE %s SET payload_encrypted = NULL, payload_expires_at = NULL WHERE payload_encrypted IS NOT NULL AND payload_expires_at < NOW()%s', $msgTable, $siteFilter),
			$params,
		);
	}
}
