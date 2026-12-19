<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Privacy;

use Doctrine\DBAL\ArrayParameterType;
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
use iikiti\Extension\Events\EventsBundle;

final readonly class EventsDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string CONTRIBUTOR_KEY = 'iikiti-events.bookings';
	public const string CATEGORY_BOOKINGS = 'events.bookings';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function getContributorKey(): string
	{
		return self::CONTRIBUTOR_KEY;
	}

	public function getPluginSlug(): string
	{
		return EventsBundle::PLUGIN_SLUG;
	}

	public function getLabel(): string
	{
		return 'Event Bookings & Tickets';
	}

	public function getExecutionPriority(): int
	{
		return 0;
	}

	public function getDataCategories(): array
	{
		return [
			new DataSubjectCategoryDescriptor(
				categoryKey: self::CATEGORY_BOOKINGS,
				label: 'Event Bookings & Attendee Tickets',
				description: 'Attendee registration records, notes, custom registration answers, and issued tickets.',
				defaultRetentionDays: 365,
				defaultAction: RetentionAction::ANONYMIZE,
			),
		];
	}

	public function exportSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectExportContext $context,
	): DataSubjectExportResult {
		$bookingsTable = $this->tableNames->resolve('events_bookings');
		$ticketsTable = $this->tableNames->resolve('events_tickets');

		$conditions = [];
		$params = [];
		if (null !== $subject->userId) {
			$conditions[] = 'user_id = :userId';
			$params['userId'] = $subject->userId;
		}
		if (null !== $subject->email && '' !== $subject->email) {
			$conditions[] = 'LOWER(attendee_email) = :email';
			$params['email'] = strtolower($subject->email);
		}
		if ([] === $conditions) {
			return DataSubjectExportResult::empty(self::CONTRIBUTOR_KEY, EventsBundle::PLUGIN_SLUG);
		}

		$where = '('.implode(' OR ', $conditions).') AND site_id = :siteId';
		$params['siteId'] = $context->siteId;

		$bookings = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, booking_number, booking_kind, event_id, occurrence_id, resource_id, attendee_name, attendee_email, attendee_phone, state, total_minor, amount_paid_minor, currency_code, custom_answers_json, notes, created_at
				 FROM %s WHERE %s ORDER BY created_at ASC',
				$bookingsTable,
				$where,
			),
			$params,
		);
		$bookingIds = array_map(static fn (array $r): int => (int) $r['id'], $bookings);

		$tickets = [];
		$tConds = [];
		$tParams = ['siteId' => $context->siteId];
		$tTypes = [];
		if (null !== $subject->email && '' !== $subject->email) {
			$tConds[] = 'LOWER(holder_email) = :email';
			$tParams['email'] = strtolower($subject->email);
		}
		if ([] !== $bookingIds) {
			$tConds[] = 'booking_id IN (:bookingIds)';
			$tParams['bookingIds'] = $bookingIds;
			$tTypes['bookingIds'] = ArrayParameterType::INTEGER;
		}
		if ([] !== $tConds) {
			$tickets = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, site_id, booking_id, event_id, occurrence_id, ticket_code, holder_name, holder_email, status, checked_in_at, created_at
					 FROM %s WHERE (%s) AND site_id = :siteId ORDER BY created_at ASC',
					$ticketsTable,
					implode(' OR ', $tConds),
				),
				$tParams,
				$tTypes,
			);
		}

		$count = count($bookings) + count($tickets);

		return new DataSubjectExportResult(
			contributorKey: self::CONTRIBUTOR_KEY,
			pluginSlug: EventsBundle::PLUGIN_SLUG,
			records: [
				self::CATEGORY_BOOKINGS => array_merge($bookings, $tickets),
			],
			recordCount: $count,
		);
	}

	public function eraseSubjectData(
		DataSubjectIdentifier $subject,
		DataSubjectErasureContext $context,
	): DataSubjectErasureResult {
		$bookingsTable = $this->tableNames->resolve('events_bookings');
		$ticketsTable = $this->tableNames->resolve('events_tickets');

		$conditions = [];
		$params = [];
		if (null !== $subject->userId) {
			$conditions[] = 'user_id = :userId';
			$params['userId'] = $subject->userId;
		}
		if (null !== $subject->email && '' !== $subject->email) {
			$conditions[] = 'LOWER(attendee_email) = :email';
			$params['email'] = strtolower($subject->email);
		}
		if ([] === $conditions) {
			return DataSubjectErasureResult::noData(self::CONTRIBUTOR_KEY, EventsBundle::PLUGIN_SLUG);
		}

		$where = '('.implode(' OR ', $conditions).') AND site_id = :siteId';
		$params['siteId'] = $context->siteId;

		$bookingIdRows = $this->connection->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE %s', $bookingsTable, $where),
			$params,
		);
		$bookingIds = array_map('intval', $bookingIdRows);

		$bookingsAffected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET user_id = NULL, attendee_name = 'Anonymized Attendee', attendee_email = 'anonymized@invalid.local', attendee_phone = NULL, custom_answers_json = NULL, notes = NULL, guest_access_token_hash = NULL, guest_access_token_expires_at = NULL WHERE %s",
				$bookingsTable,
				$where,
			),
			$params,
		);

		$ticketsAffected = 0;
		$tConds = [];
		$tParams = ['siteId' => $context->siteId];
		$tTypes = [];
		if (null !== $subject->email && '' !== $subject->email) {
			$tConds[] = 'LOWER(holder_email) = :email';
			$tParams['email'] = strtolower($subject->email);
		}
		if ([] !== $bookingIds) {
			$tConds[] = 'booking_id IN (:bookingIds)';
			$tParams['bookingIds'] = $bookingIds;
			$tTypes['bookingIds'] = ArrayParameterType::INTEGER;
		}
		if ([] !== $tConds) {
			$ticketsAffected = (int) $this->connection->executeStatement(
				sprintf(
					"UPDATE %s SET holder_name = 'Anonymized Holder', holder_email = 'anonymized@invalid.local', checkin_token_hash = encode(sha256((id::text || '-' || random()::text)::bytea), 'hex') WHERE (%s) AND site_id = :siteId",
					$ticketsTable,
					implode(' OR ', $tConds),
				),
				$tParams,
				$tTypes,
			);
		}

		$total = $bookingsAffected + $ticketsAffected;

		return new DataSubjectErasureResult(
			contributorKey: self::CONTRIBUTOR_KEY,
			pluginSlug: EventsBundle::PLUGIN_SLUG,
			outcome: $total > 0 ? DataSubjectErasureOutcome::ANONYMIZED : DataSubjectErasureOutcome::NO_DATA,
			affectedCount: $total,
		);
	}

	public function pruneExpiredData(
		string $categoryKey,
		\DateTimeImmutable $cutoff,
		?int $siteId,
		bool $dryRun,
	): RetentionPruneResult {
		if (self::CATEGORY_BOOKINGS !== $categoryKey) {
			return new RetentionPruneResult(self::CONTRIBUTOR_KEY, EventsBundle::PLUGIN_SLUG, $categoryKey, 0, 0, $dryRun);
		}

		$bookingsTable = $this->tableNames->resolve('events_bookings');
		$ticketsTable = $this->tableNames->resolve('events_tickets');
		$params = ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
		$where = "created_at < :cutoff AND state IN ('cancelled', 'refunded', 'expired', 'no_show') AND attendee_email <> 'anonymized@invalid.local'";
		if (null !== $siteId) {
			$where .= ' AND site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			$count = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $bookingsTable, $where), $params);

			return new RetentionPruneResult(self::CONTRIBUTOR_KEY, EventsBundle::PLUGIN_SLUG, $categoryKey, 0, $count, true);
		}

		$bookingIds = array_map(
			'intval',
			$this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE %s', $bookingsTable, $where), $params),
		);

		$affected = (int) $this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET user_id = NULL, attendee_name = 'Anonymized Attendee', attendee_email = 'anonymized@invalid.local', attendee_phone = NULL, custom_answers_json = NULL, notes = NULL, guest_access_token_hash = NULL, guest_access_token_expires_at = NULL WHERE %s",
				$bookingsTable,
				$where,
			),
			$params,
		);

		if ([] !== $bookingIds) {
			$this->connection->executeStatement(
				sprintf(
					"UPDATE %s SET holder_name = 'Anonymized Holder', holder_email = 'anonymized@invalid.local', checkin_token_hash = encode(sha256((id::text || '-' || random()::text)::bytea), 'hex') WHERE booking_id IN (:bookingIds)",
					$ticketsTable,
				),
				['bookingIds' => $bookingIds],
				['bookingIds' => ArrayParameterType::INTEGER],
			);
		}

		return new RetentionPruneResult(self::CONTRIBUTOR_KEY, EventsBundle::PLUGIN_SLUG, $categoryKey, 0, $affected, false);
	}
}
