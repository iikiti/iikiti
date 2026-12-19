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
use iikiti\Extension\Events\EventsBundle;

final readonly class EventBookingsExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'event_bookings';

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
		return $this->support->measure('iikiti.export.event_bookings', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Event & Resource Bookings',
			group: 'Events & Bookings',
			description: 'Export all bookings (both event registrations and resource bookings), excluding guest token hashes.',
			pluginSlug: EventsBundle::PLUGIN_SLUG,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'Booking ID', ExportFieldType::Int, sqlExpression: 'b.id'),
				new ExportFieldDefinition('booking_number', 'Booking Number', ExportFieldType::String, sqlExpression: 'b.booking_number'),
				new ExportFieldDefinition('booking_kind', 'Kind', ExportFieldType::Enum, enumValues: [EventBooking::KIND_EVENT_REGISTRATION, EventBooking::KIND_RESOURCE_BOOKING], sqlExpression: 'b.booking_kind'),
				new ExportFieldDefinition('event_id', 'Event ID', ExportFieldType::Int, sqlExpression: 'b.event_id'),
				new ExportFieldDefinition('resource_id', 'Resource ID', ExportFieldType::Int, sqlExpression: 'b.resource_id', defaultSelected: false),
				new ExportFieldDefinition('attendee_name', 'Attendee Name', ExportFieldType::String, sqlExpression: 'b.attendee_name'),
				new ExportFieldDefinition('attendee_email', 'Attendee Email', ExportFieldType::String, sqlExpression: 'b.attendee_email'),
				new ExportFieldDefinition('state', 'State', ExportFieldType::Enum, enumValues: [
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
				new ExportFieldDefinition('total_minor', 'Total Minor', ExportFieldType::Int, sqlExpression: 'b.total_minor'),
				new ExportFieldDefinition('amount_paid_minor', 'Paid Minor', ExportFieldType::Int, sqlExpression: 'b.amount_paid_minor'),
				new ExportFieldDefinition('balance_due_minor', 'Balance Due Minor', ExportFieldType::Int, sqlExpression: 'GREATEST(0, b.total_minor - b.amount_paid_minor)'),
				new ExportFieldDefinition('currency_code', 'Currency', ExportFieldType::String, sqlExpression: 'b.currency_code'),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'b.created_at'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveTable('events_bookings');
		$where = ['b.site_id = :siteId'];
		$params = ['siteId' => $request->siteId];
		$types = [];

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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s b WHERE %s', $table, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT b.id, b.booking_number, b.booking_kind, b.event_id, b.resource_id,
				        b.attendee_name, b.attendee_email, b.state, b.total_minor, b.amount_paid_minor,
				        b.currency_code, b.created_at
				 FROM %s b WHERE %s ORDER BY b.created_at DESC, b.id DESC LIMIT %d',
				$table,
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

		$rows = [];
		foreach ($rawRows as $r) {
			$totalMinor = (int) $r['total_minor'];
			$paidMinor = (int) $r['amount_paid_minor'];
			$rows[] = [
				'id' => (int) $r['id'],
				'booking_number' => (string) $r['booking_number'],
				'booking_kind' => (string) $r['booking_kind'],
				'event_id' => null !== $r['event_id'] ? (int) $r['event_id'] : null,
				'resource_id' => null !== $r['resource_id'] ? (int) $r['resource_id'] : null,
				'attendee_name' => (string) $r['attendee_name'],
				'attendee_email' => (string) $r['attendee_email'],
				'state' => (string) $r['state'],
				'total_minor' => $totalMinor,
				'amount_paid_minor' => $paidMinor,
				'balance_due_minor' => max(0, $totalMinor - $paidMinor),
				'currency_code' => (string) $r['currency_code'],
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_at'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
