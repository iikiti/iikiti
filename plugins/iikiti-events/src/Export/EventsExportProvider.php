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
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\EventsBundle;

final readonly class EventsExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'events';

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
		return $this->support->measure('iikiti.export.events', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Events',
			group: 'Events & Bookings',
			description: 'Export events with schedules, venues, capacities, and aggregated booking/ticket counts.',
			pluginSlug: EventsBundle::PLUGIN_SLUG,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'Event ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('slug', 'Slug', ExportFieldType::String, sqlExpression: 'o.evt_slug'),
				new ExportFieldDefinition('title', 'Title', ExportFieldType::String),
				new ExportFieldDefinition('status', 'Status', ExportFieldType::Enum, enumValues: Event::STATUSES, sqlExpression: 'o.evt_status'),
				new ExportFieldDefinition('is_published', 'Published', ExportFieldType::Bool, sqlExpression: 'o.is_published'),
				new ExportFieldDefinition('is_featured', 'Featured', ExportFieldType::Bool, sqlExpression: 'o.evt_is_featured'),
				new ExportFieldDefinition('attendance_mode', 'Attendance Mode', ExportFieldType::Enum, enumValues: Event::ATTENDANCE_MODES, sqlExpression: 'o.evt_attendance_mode'),
				new ExportFieldDefinition('timezone', 'Timezone', ExportFieldType::String, sqlExpression: 'o.evt_timezone'),
				new ExportFieldDefinition('start_at', 'Start At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.evt_start_at'),
				new ExportFieldDefinition('end_at', 'End At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.evt_end_at'),
				new ExportFieldDefinition('rrule', 'Recurrence Rule', ExportFieldType::String, sqlExpression: 'o.evt_rrule', defaultSelected: false),
				new ExportFieldDefinition('venue_name', 'Venue Name', ExportFieldType::String, sqlExpression: 'o.evt_venue_name'),
				new ExportFieldDefinition('online_url', 'Online URL', ExportFieldType::String, sqlExpression: 'o.evt_online_url', defaultSelected: false),
				new ExportFieldDefinition('capacity_total', 'Total Capacity', ExportFieldType::Int, sqlExpression: 'o.evt_capacity_total'),
				new ExportFieldDefinition('occurrences_count', 'Occurrences', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('tiers_count', 'Ticket Tiers', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('active_bookings_count', 'Active Bookings', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('tickets_issued_count', 'Tickets Issued', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('tickets_checked_in_count', 'Tickets Checked In', ExportFieldType::Int, filterable: false),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$objectsTable = $this->support->resolveObjectsTable();
		$where = ['o.site_id = :siteId', "o.type = 'event'"];
		$params = ['siteId' => $request->siteId];
		$types = [];

		if (ExportRequest::MODE_SELECTED === $request->mode && [] !== $request->selectedIds) {
			$where[] = 'o.id IN (:selectedIds)';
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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $objectsTable, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.evt_slug, o.evt_status, o.is_published, o.evt_is_featured, o.evt_attendance_mode,
				        o.evt_timezone, o.evt_start_at, o.evt_end_at, o.evt_rrule, o.evt_venue_name,
				        o.evt_online_url, o.evt_capacity_total, o.created_date
				 FROM %s o
				 WHERE %s
				 ORDER BY o.evt_start_at ASC NULLS LAST, o.id ASC
				 LIMIT %d',
				$objectsTable,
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

		$eventIds = array_map(static fn (array $r): int => (int) $r['id'], $rawRows);
		$props = $this->support->batchLoadProperties($eventIds, ['title']);

		$occCounts = $this->batchCountByEvent($this->support->resolveTable('events_occurrences'), $request->siteId, $eventIds);
		$tierCounts = $this->batchCountByEvent($this->support->resolveTable('events_ticket_tiers'), $request->siteId, $eventIds);
		$activeBookingCounts = $this->batchCountByEvent(
			$this->support->resolveTable('events_bookings'),
			$request->siteId,
			$eventIds,
			"AND booking_kind = 'event_registration' AND state IN ('confirmed', 'deposit_paid')",
		);
		$ticketStats = $this->batchTicketStatsByEvent($request->siteId, $eventIds);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$p = $props[$id] ?? [];
			$ts = $ticketStats[$id] ?? ['issued' => 0, 'checked_in' => 0];

			$rows[] = [
				'id' => $id,
				'slug' => (string) ($r['evt_slug'] ?? ''),
				'title' => is_string($p['title'] ?? null) ? $p['title'] : (string) ($r['evt_slug'] ?? ''),
				'status' => (string) ($r['evt_status'] ?? Event::STATUS_SCHEDULED),
				'is_published' => (bool) ($r['is_published'] ?? false),
				'is_featured' => (bool) ($r['evt_is_featured'] ?? false),
				'attendance_mode' => (string) ($r['evt_attendance_mode'] ?? Event::MODE_OFFLINE),
				'timezone' => (string) ($r['evt_timezone'] ?? 'UTC'),
				'start_at' => ExportProviderSupport::formatUtcTimestamp($r['evt_start_at'] ?? null),
				'end_at' => ExportProviderSupport::formatUtcTimestamp($r['evt_end_at'] ?? null),
				'rrule' => $r['evt_rrule'],
				'venue_name' => $r['evt_venue_name'],
				'online_url' => $r['evt_online_url'],
				'capacity_total' => null !== $r['evt_capacity_total'] ? (int) $r['evt_capacity_total'] : null,
				'occurrences_count' => $occCounts[$id] ?? 0,
				'tiers_count' => $tierCounts[$id] ?? 0,
				'active_bookings_count' => $activeBookingCounts[$id] ?? 0,
				'tickets_issued_count' => $ts['issued'],
				'tickets_checked_in_count' => $ts['checked_in'],
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}

	/**
	 * @param list<int> $eventIds
	 *
	 * @return array<int, int>
	 */
	private function batchCountByEvent(string $table, int $siteId, array $eventIds, string $extraWhere = ''): array
	{
		if ([] === $eventIds) {
			return [];
		}

		$counts = [];
		foreach (array_chunk($eventIds, 2000) as $chunk) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT event_id, COUNT(*) AS cnt FROM %s WHERE site_id = :siteId AND event_id IN (:eventIds) %s GROUP BY event_id',
					$table,
					$extraWhere,
				),
				['siteId' => $siteId, 'eventIds' => $chunk],
				['eventIds' => ArrayParameterType::INTEGER],
			);
			foreach ($rows as $row) {
				$counts[(int) $row['event_id']] = (int) $row['cnt'];
			}
		}

		return $counts;
	}

	/**
	 * @param list<int> $eventIds
	 *
	 * @return array<int, array{issued: int, checked_in: int}>
	 */
	private function batchTicketStatsByEvent(int $siteId, array $eventIds): array
	{
		if ([] === $eventIds) {
			return [];
		}

		$table = $this->support->resolveTable('events_tickets');
		$stats = [];
		foreach (array_chunk($eventIds, 2000) as $chunk) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT event_id,
					        COUNT(*) FILTER (WHERE status IN ('issued', 'checked_in')) AS issued_cnt,
					        COUNT(*) FILTER (WHERE status = 'checked_in') AS checked_in_cnt
					 FROM %s
					 WHERE site_id = :siteId AND event_id IN (:eventIds)
					 GROUP BY event_id",
					$table,
				),
				['siteId' => $siteId, 'eventIds' => $chunk],
				['eventIds' => ArrayParameterType::INTEGER],
			);
			foreach ($rows as $row) {
				$stats[(int) $row['event_id']] = [
					'issued' => (int) $row['issued_cnt'],
					'checked_in' => (int) $row['checked_in_cnt'],
				];
			}
		}

		return $stats;
	}
}
