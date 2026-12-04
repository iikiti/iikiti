<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit;

use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Transfer\SiteTransferCatalog;

/**
 * Public API for recording audit events. Plugins and core code must use this
 * service rather than {@see AuditLogger} directly.
 *
 * Every recorded change requires a human-readable summary so the audit log can
 * be read at a glance. Use {@see record()} for a sub-action inside the current
 * request, and {@see openEvent()} / {@see closeEvent()} to group a whole
 * operation (for example a login) under one top-level entry.
 */
class AuditRecorder
{
	public function __construct(
		private readonly AuditLogger $logger,
		private readonly ?AuditActionRegistry $actionRegistry = null,
		private readonly ?TableRegistry $tableRegistry = null,
	) {
	}

	public function getActionRegistry(): ?AuditActionRegistry
	{
		return $this->actionRegistry;
	}

	public function isSupportedAction(string $action): bool
	{
		if (null === $this->actionRegistry) {
			return in_array($action, \iikiti\CMS\Entity\AuditLogEntry::ACTIONS, true);
		}

		return $this->actionRegistry->isValid($action);
	}

	/**
	 * Records a change. Within an open event it becomes a sub-event; otherwise
	 * it is written as its own top-level event.
	 *
	 * @param array<string,mixed>|null $beforeState
	 * @param array<string,mixed>|null $afterState
	 * @param array<string,mixed>      $details     Technical detail for this change
	 */
	public function record(
		string $summary,
		string $action,
		string $objectType,
		int|string|null $objectId = null,
		?array $beforeState = null,
		?array $afterState = null,
		array $details = [],
	): void {
		$this->assertSummary($summary);

		$this->logger->log(
			$action,
			$objectType,
			$objectId,
			$beforeState,
			$afterState,
			'user',
			['summary' => $summary, 'details' => $details],
			true,
			$summary,
		);
	}

	/**
	 * Records an action targeting a registered non-DbObject table row.
	 *
	 * Validates the table against {@see TableRegistry} (when injected), redacts
	 * sensitive fields, and stores non-numeric/composite record keys safely in
	 * `details.record_key` so `audit_log_entries.object_id` (BIGINT) never fails.
	 *
	 * @param array<string,mixed>|null $beforeState
	 * @param array<string,mixed>|null $afterState
	 * @param array<string,mixed>      $details
	 */
	public function recordTableAction(
		string $tableName,
		string $action,
		string $summary,
		int|string|null $recordId = null,
		?array $beforeState = null,
		?array $afterState = null,
		array $details = [],
	): void {
		$this->assertSummary($summary);

		$table = null !== $this->tableRegistry ? $this->tableRegistry->get($tableName) : null;
		$objectType = null !== $table ? $table->auditObjectType : $tableName;
		$owner = null !== $table ? $table->owner : 'unknown';

		$objectId = null;
		$mergedDetails = array_merge(['table' => null !== $table ? $table->name : $tableName, 'owner' => $owner], $details);
		if (null !== $recordId) {
			$raw = (string) $recordId;
			if (ctype_digit($raw) && '0' !== $raw) {
				$objectId = $recordId;
			} else {
				$mergedDetails['record_key'] = $raw;
			}
		}

		$this->record(
			$summary,
			$action,
			$objectType,
			$objectId,
			null !== $beforeState ? $this->redactTableState($beforeState, $table) : null,
			null !== $afterState ? $this->redactTableState($afterState, $table) : null,
			$mergedDetails,
		);
	}

	private const MAX_AUDIT_VALUE_LENGTH = 4096;

	/**
	 * @param array<string,mixed> $state
	 *
	 * @return array<string,mixed>
	 */
	private function redactTableState(array $state, ?TableDefinition $table): array
	{
		$out = [];
		foreach ($state as $key => $value) {
			$dot = strrpos($key, '.');
			$unqualified = false !== $dot ? substr($key, $dot + 1) : $key;
			if (($table?->isColumnSensitive($unqualified) ?? false) || SiteTransferCatalog::isSensitiveName($unqualified)) {
				$out[$key] = '[REDACTED]';
				continue;
			}
			$out[$key] = self::capAndRedactValue($value);
		}

		return $out;
	}

	private static function capAndRedactValue(mixed $value): mixed
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->format(DATE_ATOM);
		}
		if ($value instanceof \BackedEnum) {
			return $value->value;
		}
		if (is_string($value) && strlen($value) > self::MAX_AUDIT_VALUE_LENGTH) {
			return substr($value, 0, self::MAX_AUDIT_VALUE_LENGTH).'...[truncated]';
		}
		if (is_array($value)) {
			$redacted = [];
			foreach ($value as $k => $v) {
				$redacted[$k] = is_string($k) && SiteTransferCatalog::isSensitiveName($k) ? '[REDACTED]' : self::capAndRedactValue($v);
			}
			$encoded = json_encode($redacted);
			if (false !== $encoded && strlen($encoded) > self::MAX_AUDIT_VALUE_LENGTH) {
				return '[truncated array]';
			}

			return $redacted;
		}

		return $value;
	}

	/**
	 * Opens a top-level event grouping the changes recorded until
	 * {@see closeEvent()}. Does nothing if an event is already open.
	 *
	 * @param array<string,mixed> $details
	 */
	public function openEvent(string $action, string $summary, array $details = []): void
	{
		$this->assertSummary($summary);

		$this->logger->openEvent($action, $summary, ['details' => $details]);
	}

	/**
	 * Closes the open event. It is persisted only if it has sub-events.
	 */
	public function closeEvent(): void
	{
		$this->logger->closeEvent();
	}

	private function assertSummary(string $summary): void
	{
		if ('' === trim($summary)) {
			throw new \InvalidArgumentException('Audit events require a non-empty human-readable summary.');
		}
	}
}
