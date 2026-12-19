<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Export\Condition\ConditionGroup;
use iikiti\CMS\Export\Condition\InMemoryConditionEvaluator;
use iikiti\CMS\Export\Condition\SqlConditionCompiler;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportPreviewResult;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Contract\ExportResult;
use iikiti\CMS\Profiler\ProfilerTimer;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Shared DBAL helpers for export dataset providers: batch-loads non-secret
 * object_properties (zero N+1s), handles PostgreSQL BIGINT key casting,
 * normalizes UTC timestamps, and enforces consistent SQL / in-memory filtering
 * with bounded scan caps.
 */
final class ExportProviderSupport implements ResetInterface
{
	private ?string $resolvedObjectsTable = null;

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SqlConditionCompiler $sqlCompiler,
		private readonly InMemoryConditionEvaluator $inMemoryEvaluator,
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	public function reset(): void
	{
		$this->resolvedObjectsTable = null;
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function measure(string $name, callable $callback, string $category = 'export'): mixed
	{
		if (null === $this->profilerTimer) {
			return $callback();
		}

		return $this->profilerTimer->measure($name, $callback, $category);
	}

	public function resolveTable(string $logicalName): string
	{
		return $this->tableNames->resolve($logicalName);
	}

	/**
	 * Resolves the objects table safely, preferring `objects` when available
	 * and falling back to `object_lookup` for SchemaTool-created test schemas.
	 */
	public function resolveObjectsTable(): string
	{
		if (null !== $this->resolvedObjectsTable) {
			return $this->resolvedObjectsTable;
		}

		$objects = $this->tableNames->resolve('objects');
		$exists = $this->connection->fetchOne('SELECT to_regclass(:name)', ['name' => $objects]);
		$this->resolvedObjectsTable = (null !== $exists && false !== $exists) ?
			$objects :
			$this->tableNames->resolve('object_lookup');

		return $this->resolvedObjectsTable;
	}

	/**
	 * Batch-loads non-secret object_properties for a list of object IDs.
	 * Always casts object_id keys to int and excludes secret = TRUE rows.
	 *
	 * @param list<int>    $objectIds
	 * @param list<string> $names
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function batchLoadProperties(array $objectIds, array $names): array
	{
		if ([] === $objectIds || [] === $names) {
			return [];
		}

		$table = $this->tableNames->resolve('object_properties');
		$uniqueIds = array_values(array_unique(array_map('intval', $objectIds)));
		$result = [];

		// Chunk large ID lists to stay well below PostgreSQL parameter limits.
		foreach (array_chunk($uniqueIds, 2000) as $chunk) {
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT object_id, name, value FROM %s WHERE object_id IN (:ids) AND name IN (:names) AND secret = FALSE',
					$table,
				),
				[
					'ids' => $chunk,
					'names' => $names,
				],
				[
					'ids' => ArrayParameterType::INTEGER,
					'names' => ArrayParameterType::STRING,
				],
			);

			foreach ($rows as $row) {
				$oid = (int) $row['object_id'];
				$name = (string) $row['name'];
				$rawVal = $row['value'];
				if (is_string($rawVal)) {
					$decoded = json_decode($rawVal, true);
					$result[$oid][$name] = (JSON_ERROR_NONE === json_last_error()) ? $decoded : $rawVal;
				} else {
					$result[$oid][$name] = $rawVal;
				}
			}
		}

		return $result;
	}

	/**
	 * Returns true if the condition tree can be safely pushed down entirely to SQL.
	 */
	public function canPushDownSql(?ConditionGroup $conditions, ExportDatasetDefinition $dataset): bool
	{
		if (null === $conditions || $conditions->isEmpty()) {
			return true;
		}

		return $conditions->allFieldsSupportSql(static function (string $fieldKey) use ($dataset): bool {
			$field = $dataset->getField($fieldKey);

			return null !== $field && null !== $field->sqlExpression && '' !== $field->sqlExpression;
		});
	}

	/**
	 * @return array{sql: string, params: array<string, mixed>, types: array<string, \Doctrine\DBAL\ParameterType|ArrayParameterType>}
	 */
	public function compileSqlConditions(ConditionGroup $conditions, ExportDatasetDefinition $dataset): array
	{
		return $this->sqlCompiler->compile($conditions, $dataset);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public function matchesInMemory(ConditionGroup $conditions, array $row, ExportDatasetDefinition $dataset): bool
	{
		return $this->inMemoryEvaluator->matches($conditions, $row, $dataset);
	}

	/**
	 * Builds either ExportPreviewResult or ExportResult from materialized
	 * associative row maps, applying in-memory filtering when needed and
	 * enforcing maxRows.
	 *
	 * @param list<array<string, mixed>> $candidateRows
	 * @param bool                       $scanTruncated True when the underlying DB scan hit MAX_SCAN_ROWS
	 */
	public function finalizeExportResult(
		ExportDatasetDefinition $dataset,
		ExportRequest $request,
		array $candidateRows,
		?int $sqlTotalMatching = null,
		bool $scanTruncated = false,
	): ExportResult {
		$selectedFields = $dataset->resolveSelectedFields($request->columns);
		$headers = array_map(static fn (ExportFieldDefinition $f): string => $f->label, $selectedFields);
		$columnKeys = array_map(static fn (ExportFieldDefinition $f): string => $f->key, $selectedFields);

		$needsMemoryFilter = null !== $request->conditions && !$request->conditions->isEmpty() && !$this->canPushDownSql($request->conditions, $dataset);
		$filteredRows = $candidateRows;
		if ($needsMemoryFilter) {
			$filteredRows = [];
			foreach ($candidateRows as $row) {
				if ($this->inMemoryEvaluator->matches($request->conditions, $row, $dataset)) {
					$filteredRows[] = $row;
				}
			}
		}

		$totalMatching = $needsMemoryFilter ? count($filteredRows) : ($sqlTotalMatching ?? count($filteredRows));
		$limit = null !== $request->limit ? min($request->limit, $dataset->maxRows) : $dataset->maxRows;
		$truncated = $scanTruncated || $totalMatching > $limit || count($filteredRows) > $limit;

		$sliced = array_slice($filteredRows, 0, $limit);
		$outputRows = [];
		foreach ($sliced as $row) {
			$cells = [];
			foreach ($selectedFields as $field) {
				$cells[] = self::normalizeCell($row[$field->key] ?? null);
			}
			$outputRows[] = $cells;
		}

		return new ExportResult(
			headers: $headers,
			columnKeys: $columnKeys,
			rows: $outputRows,
			rowCount: count($outputRows),
			totalMatching: $totalMatching,
			truncated: $truncated,
		);
	}

	/**
	 * @param list<array<string, mixed>> $candidateRows
	 */
	public function finalizePreviewResult(
		ExportDatasetDefinition $dataset,
		ExportRequest $request,
		array $candidateRows,
		int $sampleLimit = 5,
		?int $sqlTotalMatching = null,
		bool $scanTruncated = false,
	): ExportPreviewResult {
		$selectedFields = $dataset->resolveSelectedFields($request->columns);
		$columns = array_map(static fn (ExportFieldDefinition $f): array => [
			'key' => $f->key,
			'label' => $f->label,
		], $selectedFields);

		$needsMemoryFilter = null !== $request->conditions && !$request->conditions->isEmpty() && !$this->canPushDownSql($request->conditions, $dataset);
		$filteredRows = $candidateRows;
		if ($needsMemoryFilter) {
			$filteredRows = [];
			foreach ($candidateRows as $row) {
				if ($this->inMemoryEvaluator->matches($request->conditions, $row, $dataset)) {
					$filteredRows[] = $row;
				}
			}
		}

		$totalMatching = $needsMemoryFilter ? count($filteredRows) : ($sqlTotalMatching ?? count($filteredRows));
		$truncated = $scanTruncated || $totalMatching > $dataset->maxRows;
		$effectiveSample = min($sampleLimit, $request->limit ?? $sampleLimit);
		$sliced = array_slice($filteredRows, 0, max(1, $effectiveSample));

		$sampleRows = [];
		foreach ($sliced as $row) {
			$cells = [];
			foreach ($selectedFields as $field) {
				$cells[] = self::normalizeCell($row[$field->key] ?? null);
			}
			$sampleRows[] = $cells;
		}

		return new ExportPreviewResult(
			totalMatching: $totalMatching,
			maxRows: $dataset->maxRows,
			truncated: $truncated,
			columns: $columns,
			sampleRows: $sampleRows,
		);
	}

	public static function formatUtcTimestamp(mixed $value): ?string
	{
		if (null === $value || '' === $value) {
			return null;
		}
		if ($value instanceof \DateTimeInterface) {
			return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		}
		if (!is_string($value)) {
			return null;
		}

		try {
			return new \DateTimeImmutable($value, new \DateTimeZone('UTC'))->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		} catch (\DateMalformedStringException) {
			return $value;
		}
	}

	public static function normalizeCell(mixed $value): string|int|float|bool|null
	{
		if (null === $value || is_int($value) || is_float($value) || is_bool($value) || is_string($value)) {
			return $value;
		}
		if ($value instanceof \DateTimeInterface) {
			return self::formatUtcTimestamp($value);
		}
		if (is_array($value)) {
			// Flatten simple scalar lists; encode structured objects as compact JSON.
			$allScalar = true;
			foreach ($value as $k => $v) {
				if (!is_int($k) || (null !== $v && !is_scalar($v))) {
					$allScalar = false;
					break;
				}
			}
			if ($allScalar) {
				return implode(', ', array_map(static fn (mixed $v): string => null === $v ? '' : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v), $value));
			}

			$encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

			return false !== $encoded ? $encoded : '';
		}

		return '';
	}
}
