<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit;

use iikiti\CMS\Entity\AuditLogEntry;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableRegistry;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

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
	private const ACTION_REGEX = '/^[a-z][a-z0-9_]{1,31}$/D';

	/** @var list<string> */
	private const GENERIC_PARENT_ACTIONS = ['request', 'command'];

	private const MAX_AUDIT_VALUE_LENGTH = 4096;

	public function __construct(
		private readonly AuditLogger $logger,
		private readonly ?AuditActionRegistry $actionRegistry = null,
		private readonly ?TableRegistry $tableRegistry = null,
		private readonly ?LoggerInterface $psrLogger = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
	}

	public function getActionRegistry(): ?AuditActionRegistry
	{
		return $this->actionRegistry;
	}

	public function isSupportedAction(string $action): bool
	{
		if (null === $this->actionRegistry) {
			return in_array($action, AuditLogEntry::ACTIONS, true);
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
		?int $siteId = null,
		string $actorType = 'user',
		bool $flush = true,
	): void {
		$this->assertSummary($summary);
		$normalizedAction = $this->validateAndNormalizeAction($action);
		$normalizedActorType = $this->validateActorType($actorType);

		$normalizedObjectId = null;
		$mergedDetails = $details;
		if (null !== $objectId) {
			$rawId = (string) $objectId;
			if (ctype_digit($rawId) && '0' !== $rawId) {
				$normalizedObjectId = $objectId;
			} else {
				$mergedDetails['record_key'] ??= $rawId;
			}
		}

		$extraContext = ['summary' => $summary, 'details' => $mergedDetails];
		if (null !== $siteId) {
			$extraContext['site_id'] = $siteId;
		}

		$this->logger->log(
			$normalizedAction,
			$objectType,
			$normalizedObjectId,
			$beforeState,
			$afterState,
			$normalizedActorType,
			$extraContext,
			$flush,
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
		?int $siteId = null,
		string $actorType = 'user',
		bool $flush = true,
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
			$siteId,
			$actorType,
			$flush,
		);
	}

	/**
	 * Opens a top-level event grouping the changes recorded until
	 * {@see closeEvent()}. Does nothing if an event is already open.
	 *
	 * @param array<string,mixed> $details
	 */
	public function openEvent(
		string $action,
		string $summary,
		array $details = [],
		?int $siteId = null,
		string $actorType = 'user',
	): void {
		$this->assertSummary($summary);
		$normalizedAction = $this->validateAndNormalizeAction($action, allowGeneric: true);
		$normalizedActorType = $this->validateActorType($actorType);

		$extraContext = ['details' => $details];
		if (null !== $siteId) {
			$extraContext['site_id'] = $siteId;
		}

		$this->logger->openEvent($normalizedAction, $summary, $extraContext, $normalizedActorType);
	}

	/**
	 * Closes the open event. It is persisted only if it has sub-events.
	 */
	public function closeEvent(): void
	{
		$this->logger->closeEvent();
	}

	private function validateAndNormalizeAction(string $action, bool $allowGeneric = false): string
	{
		$trimmed = trim($action);
		if ($allowGeneric && in_array($trimmed, self::GENERIC_PARENT_ACTIONS, true)) {
			return $trimmed;
		}

		$formatValid = 1 === preg_match(self::ACTION_REGEX, $trimmed);
		$registered = $formatValid && $this->isSupportedAction($trimmed);
		if ($formatValid && $registered) {
			return $trimmed;
		}

		if ($this->isStrictEnvironment()) {
			if (!$formatValid) {
				throw new \InvalidArgumentException(sprintf('Invalid audit action "%s": must match %s (lowercase alphanumeric with underscores, max 32 chars).', $action, self::ACTION_REGEX));
			}

			throw new \InvalidArgumentException(sprintf('Unregistered audit action "%s": add core actions to %s::ACTIONS or register plugin actions via %s.', $trimmed, AuditLogEntry::class, AuditActionProviderInterface::class));
		}

		$this->psrLogger?->warning('Invalid or unregistered audit action recorded; sanitizing for production safety.', [
			'action' => $action,
			'formatValid' => $formatValid,
			'registered' => $registered,
		]);

		$sanitized = preg_replace('/[^a-z0-9_]/', '_', strtolower($trimmed)) ?? '';
		$sanitized = ltrim($sanitized, '_0123456789');
		$sanitized = substr($sanitized, 0, 32);

		return '' !== $sanitized && strlen($sanitized) >= 2 ? $sanitized : 'unknown_action';
	}

	private function validateActorType(string $actorType): string
	{
		if (in_array($actorType, AuditLogEntry::ACTOR_TYPES, true)) {
			return $actorType;
		}

		if ($this->isStrictEnvironment()) {
			throw new \InvalidArgumentException(sprintf('Invalid audit actorType "%s": expected one of %s.', $actorType, implode(', ', AuditLogEntry::ACTOR_TYPES)));
		}

		$this->psrLogger?->warning('Invalid audit actorType provided; falling back to "user".', [
			'actorType' => $actorType,
		]);

		return 'user';
	}

	private function isStrictEnvironment(): bool
	{
		return in_array($this->environment, ['dev', 'test'], true);
	}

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

	private function assertSummary(string $summary): void
	{
		if ('' === trim($summary)) {
			throw new \InvalidArgumentException('Audit events require a non-empty human-readable summary.');
		}
	}
}
