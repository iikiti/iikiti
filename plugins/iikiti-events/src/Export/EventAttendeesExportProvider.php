<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Export;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportDatasetProviderInterface;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;
use iikiti\CMS\Export\Contract\ExportPreviewResult;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Contract\ExportResult;
use iikiti\CMS\Export\Provider\ExportProviderSupport;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\EventsBundle;

/**
 * Exports ticket/holder-level event attendees with a booking-level fallback
 * (`row_type = booking_only`) for event registrations without issued tickets.
 * Excludes resource bookings and never emits token hashes.
 * Selection mode is keyed unambiguously by `booking_id`.
 */
final readonly class EventAttendeesExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'event_attendees';

	public function __construct(
		private Connection $connection,
		private ExportProviderSupport $support,
	) {
	}

	public function getDatasets(int $siteId): array
	{
		return [$this->definition()];
	}

	public function supports(string $datasetKey, int $siteId): bool
	{
		return self::DATASET_KEY === $datasetKey;
	}

	public function preview(ExportRequest $request, int $sampleLimit = 5): ExportPreviewResult
	{
		$def = $this->definition();
		$data = $this->fetchRows($def, $request, isPreview: true, sampleLimit: $sampleLimit);

		return $this->support->finalizePreviewResult($def, $request, $data['rows'], $sampleLimit, $data['sqlTotal'], $data['truncated']);
	}

	public function export(ExportRequest $request): ExportResult
	{
		return $this->support->measure('iikiti.export.event_attendees', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Event Attendees',
			group: 'Events & Bookings',
			description: 'Export ticket/holder-level event attendees (plus booking-only fallback for registrations without tickets). Selection uses Booking ID.',
			pluginSlug: EventsBundle::PLUGIN_SLUG,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			supportsSelection: true,
			selectionKeyLabel: 'Booking ID',
			fields: [
				new ExportFieldDefinition('row_type', 'Row Type', ExportFieldType::Enum, enumValues: ['ticket', 'booking_only'], sqlExpression: "CASE WHEN t.id IS NOT NULL THEN 'ticket' ELSE 'booking_only' END"),
				new ExportFieldDefinition('event_id', 'Event ID', ExportFieldType::Int, sqlExpression: 'COALESCE(t.event_id, b.event_id)'),
				new ExportFieldDefinition('event_slug', 'Event Slug', ExportFieldType::String),
				new ExportFieldDefinition('event_title', 'Event Title', ExportFieldType::String),
				new ExportFieldDefinition('occurrence_key', 'Occurrence Key', ExportFieldType::String, sqlExpression: 'o.occurrence_key'),
				new ExportFieldDefinition('occurrence_start_at', 'Occurrence Start (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.start_at'),
				new ExportFieldDefinition('occurrence_end_at', 'Occurrence End (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.end_at', defaultSelected: false),
				new ExportFieldDefinition('booking_number', 'Booking Number', ExportFieldType::String, sqlExpression: 'b.booking_number'),
				new ExportFieldDefinition('booking_state', 'Booking State', ExportFieldType::Enum, enumValues: [
					EventBooking::STATE_DRAFT,
					EventBooking::STATE_HELD,
					EventBooking::STATE_AWAITING_PAYMENT,
					EventBooking::STATE_DEPOSIT_PAID,
					EventBooking::STATE_CONFIRMED,
					EventBooking::STATE_CANCELLED,
					EventBooking::STATE_REFUNDED,
					EventBooking::STATE_EXPIRED,
					EventBooking::STATE_NO_SHOW,
				], sqlExpression: 'b.state'),
				new ExportFieldDefinition('ticket_code', 'Ticket Code', ExportFieldType::String, sqlExpression: 't.ticket_code'),
				new ExportFieldDefinition('ticket_tier', 'Ticket Tier', ExportFieldType::String, sqlExpression: 'tr.name'),
				new ExportFieldDefinition('ticket_status', 'Ticket Status', ExportFieldType::Enum, enumValues: [
					EventTicket::STATUS_ISSUED,
					EventTicket::STATUS_CHECKED_IN,
					EventTicket::STATUS_CANCELLED,
					EventTicket::STATUS_REFUNDED,
				], sqlExpression: 't.status'),
				new ExportFieldDefinition('checked_in_at', 'Checked In At (UTC)', ExportFieldType::Datetime, sqlExpression: 't.checked_in_at'),
				new ExportFieldDefinition('attendee_name', 'Attendee Name', ExportFieldType::String, sqlExpression: 'COALESCE(t.holder_name, b.attendee_name)'),
				new ExportFieldDefinition('attendee_email', 'Attendee Email', ExportFieldType::String, sqlExpression: 'COALESCE(t.holder_email, b.attendee_email)'),
				new ExportFieldDefinition('attendee_phone', 'Attendee Phone', ExportFieldType::String, sqlExpression: 'b.attendee_phone'),
				new ExportFieldDefinition('booker_name', 'Booker Name', ExportFieldType::String, sqlExpression: 'b.attendee_name', defaultSelected: false),
				new ExportFieldDefinition('booker_email', 'Booker Email', ExportFieldType::String, sqlExpression: 'b.attendee_email', defaultSelected: false),
				new ExportFieldDefinition('booking_total_minor', 'Booking Total Minor', ExportFieldType::Int, sqlExpression: 'b.total_minor'),
				new ExportFieldDefinition('booking_paid_minor', 'Booking Paid Minor', ExportFieldType::Int, sqlExpression: 'b.amount_paid_minor'),
				new ExportFieldDefinition('booking_balance_due_minor', 'Booking Balance Due Minor', ExportFieldType::Int, sqlExpression: 'GREATEST(0, b.total_minor - b.amount_paid_minor)'),
				new ExportFieldDefinition('currency_code', 'Currency', ExportFieldType::String, sqlExpression: 'b.currency_code'),
				new ExportFieldDefinition('custom_answers', 'Custom Answers', ExportFieldType::String, filterable: false, defaultSelected: false),
				new ExportFieldDefinition('notes', 'Notes', ExportFieldType::String, sqlExpression: 'b.notes', defaultSelected: false),
				new ExportFieldDefinition('registered_at', 'Registered At (UTC)', ExportFieldType::Datetime, sqlExpression: 'b.created_at'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$bookingsTable = $this->support->resolveTable('events_bookings');
		$ticketsTable = $this->support->resolveTable('events_tickets');
		$occTable = $this->support->resolveTable('events_occurrences');
		$tiersTable = $this->support->resolveTable('events_ticket_tiers');

		$fromSql = sprintf(
			'FROM %s b
			 LEFT JOIN %s t ON t.booking_id = b.id AND t.site_id = b.site_id
			 LEFT JOIN %s o ON o.id = COALESCE(t.occurrence_id, b.occurrence_id) AND o.site_id = b.site_id
			 LEFT JOIN %s tr ON tr.id = t.tier_id AND tr.site_id = b.site_id',
			$bookingsTable,
			$ticketsTable,
			$occTable,
			$tiersTable,
		);

		$where = ['b.site_id = :siteId', "b.booking_kind = 'event_registration'"];
		$params = ['siteId' => $request->siteId];
		$types = [];

		// Selection mode is keyed by booking_id to avoid ticket.id vs booking.id collisions.
		if (ExportRequest::MODE_SELECTED === $request->mode && [] !== $request->selectedIds) {
			$where[] = 'b.id IN (:selectedIds)';
			$params['selectedIds'] = $request->selectedIds;
			$types['selectedIds'] = ArrayParameterType::INTEGER;
		}

		$canPushDown = $this->support->canPushDownSql($request->conditions, $def);
		if ($canPushDown && null !== $request->conditions && !$request->conditions->isEmpty()) {
			$compiled = $this->support->compileSqlConditions($request->conditions, $def);
			if ('' !== $compiled['sql']) {
				$where[] = '('.$compiled['sql'].')';
				$params = array_merge($params, $compiled['params']);
				$types = array_merge($types, $compiled['types']);
			}
		}

		$whereSql = implode(' AND ', $where);
		$sqlTotal = null;
		if ($canPushDown) {
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) %s WHERE %s', $fromSql, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT
					CASE WHEN t.id IS NOT NULL THEN 'ticket' ELSE 'booking_only' END AS row_type,
					COALESCE(t.event_id, b.event_id) AS resolved_event_id,
					o.occurrence_key,
					o.start_at AS occurrence_start_at,
					o.end_at AS occurrence_end_at,
					b.booking_number,
					b.state AS booking_state,
					t.ticket_code,
					tr.name AS ticket_tier,
					t.status AS ticket_status,
					t.checked_in_at,
					COALESCE(t.holder_name, b.attendee_name) AS attendee_name,
					COALESCE(t.holder_email, b.attendee_email) AS attendee_email,
					b.attendee_phone,
					b.attendee_name AS booker_name,
					b.attendee_email AS booker_email,
					b.total_minor AS booking_total_minor,
					b.amount_paid_minor AS booking_paid_minor,
					b.currency_code,
					b.custom_answers_json,
					b.notes,
					b.created_at AS registered_at
				 %s
				 WHERE %s
				 ORDER BY COALESCE(t.event_id, b.event_id) ASC NULLS LAST, o.start_at ASC NULLS LAST, b.created_at DESC, t.id ASC NULLS LAST
				 LIMIT %d",
				$fromSql,
				$whereSql,
				$limit + ($canPushDown ? 0 : 1),
			),
			$params,
			$types,
		);

		$scanTruncated = !$canPushDown && count($rawRows) > $limit;
		if ($scanTruncated) {
			$rawRows = array_slice($rawRows, 0, $limit);
		}

		$eventIds = array_values(array_unique(array_filter(
			array_map(static fn (array $r): int => (int) ($r['resolved_event_id'] ?? 0), $rawRows),
			static fn (int $id): bool => $id > 0,
		)));

		$eventMeta = $this->batchLoadEventMeta($request->siteId, $eventIds);

		$rows = [];
		foreach ($rawRows as $r) {
			$eventId = null !== $r['resolved_event_id'] ? (int) $r['resolved_event_id'] : null;
			$meta = (null !== $eventId && isset($eventMeta[$eventId])) ? $eventMeta[$eventId] : ['slug' => '', 'title' => ''];
			$totalMinor = (int) $r['booking_total_minor'];
			$paidMinor = (int) $r['booking_paid_minor'];

			$customAnswers = $r['custom_answers_json'];
			if (is_array($customAnswers)) {
				$customAnswers = json_encode($customAnswers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			}

			$rows[] = [
				'row_type' => (string) $r['row_type'],
				'event_id' => $eventId,
				'event_slug' => $meta['slug'],
				'event_title' => $meta['title'],
				'occurrence_key' => $r['occurrence_key'],
				'occurrence_start_at' => ExportProviderSupport::formatUtcTimestamp($r['occurrence_start_at'] ?? null),
				'occurrence_end_at' => ExportProviderSupport::formatUtcTimestamp($r['occurrence_end_at'] ?? null),
				'booking_number' => (string) $r['booking_number'],
				'booking_state' => (string) $r['booking_state'],
				'ticket_code' => $r['ticket_code'],
				'ticket_tier' => $r['ticket_tier'],
				'ticket_status' => $r['ticket_status'],
				'checked_in_at' => ExportProviderSupport::formatUtcTimestamp($r['checked_in_at'] ?? null),
				'attendee_name' => (string) $r['attendee_name'],
				'attendee_email' => (string) $r['attendee_email'],
				'attendee_phone' => $r['attendee_phone'],
				'booker_name' => (string) $r['booker_name'],
				'booker_email' => (string) $r['booker_email'],
				'booking_total_minor' => $totalMinor,
				'booking_paid_minor' => $paidMinor,
				'booking_balance_due_minor' => max(0, $totalMinor - $paidMinor),
				'currency_code' => (string) $r['currency_code'],
				'custom_answers' => is_string($customAnswers) ? $customAnswers : null,
				'notes' => $r['notes'],
				'registered_at' => ExportProviderSupport::formatUtcTimestamp($r['registered_at'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}

	/**
	 * @param list<int> $eventIds
	 *
	 * @return array<int, array{slug: string, title: string}>
	 */
	private function batchLoadEventMeta(int $siteId, array $eventIds): array
	{
		if ([] === $eventIds) {
			return [];
		}

		$objectsTable = $this->support->resolveObjectsTable();
		$meta = [];
		foreach (array_chunk($eventIds, 2000) as $chunk) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf("SELECT id, evt_slug FROM %s WHERE site_id = :siteId AND type = 'event' AND id IN (:ids)", $objectsTable),
				['siteId' => $siteId, 'ids' => $chunk],
				['ids' => ArrayParameterType::INTEGER],
			);
			foreach ($rows as $row) {
				$id = (int) $row['id'];
				$slug = (string) ($row['evt_slug'] ?? '');
				$meta[$id] = ['slug' => $slug, 'title' => $slug];
			}
		}

		$props = $this->support->batchLoadProperties(array_keys($meta), ['title']);
		foreach ($props as $id => $p) {
			if (is_string($p['title'] ?? null) && '' !== trim($p['title'])) {
				$meta[$id]['title'] = $p['title'];
			}
		}

		return $meta;
	}
}
