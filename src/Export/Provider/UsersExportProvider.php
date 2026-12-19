<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportDatasetProviderInterface;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;
use iikiti\CMS\Export\Contract\ExportPreviewResult;
use iikiti\CMS\Export\Contract\ExportRequest;
use iikiti\CMS\Export\Contract\ExportResult;

/**
 * Exports global CMS user accounts (admin-only). Reads emails and
 * account_status from non-secret object_properties and strictly excludes
 * password hashes, MFA secrets, backup codes, and tokens.
 */
final readonly class UsersExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'users';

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
		return $this->support->measure('iikiti.export.users', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Users',
			group: 'System',
			description: 'Export CMS user accounts (excluding credentials, MFA secrets, and tokens).',
			pluginSlug: null,
			requiredPermission: 'ROLE_SUPER_ADMIN',
			siteScoped: false,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('username', 'Username', ExportFieldType::String),
				new ExportFieldDefinition('emails', 'Emails', ExportFieldType::String),
				new ExportFieldDefinition('account_status', 'Account Status', ExportFieldType::Enum, enumValues: ['active', 'deactivated']),
				new ExportFieldDefinition('created_at', 'Created At (UTC)', ExportFieldType::Datetime, sqlExpression: 'o.created_date'),
			],
		);
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, sqlTotal: int|null, truncated: bool}
	 */
	private function fetchRows(ExportDatasetDefinition $def, ExportRequest $request, bool $isPreview, int $sampleLimit): array
	{
		$table = $this->support->resolveObjectsTable();
		$where = ["o.type = 'user'"];
		$params = [];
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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $table, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT o.id, o.created_date
				 FROM %s o
				 WHERE %s
				 ORDER BY o.id ASC
				 LIMIT %d',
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

		$ids = array_map(static fn (array $r): int => (int) $r['id'], $rawRows);
		$props = $this->support->batchLoadProperties($ids, ['username', 'emails', 'account_status']);

		$rows = [];
		foreach ($rawRows as $r) {
			$id = (int) $r['id'];
			$p = $props[$id] ?? [];
			$emails = $p['emails'] ?? [];
			$emailStr = is_array($emails) ? implode(', ', array_map('strval', $emails)) : (is_string($emails) ? $emails : '');

			$rows[] = [
				'id' => $id,
				'username' => is_string($p['username'] ?? null) ? $p['username'] : '',
				'emails' => $emailStr,
				'account_status' => is_string($p['account_status'] ?? null) ? $p['account_status'] : 'active',
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
