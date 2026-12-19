<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Export;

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
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;

/**
 * Exports comments for a site. Strictly excludes comment_ip_hash.
 */
final readonly class CommentsExportProvider implements ExportDatasetProviderInterface
{
	public const string DATASET_KEY = 'comments';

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
		return $this->support->measure('iikiti.export.comments', function () use ($request): ExportResult {
			$def = $this->definition();
			$data = $this->fetchRows($def, $request, isPreview: false, sampleLimit: 0);

			return $this->support->finalizeExportResult($def, $request, $data['rows'], $data['sqlTotal'], $data['truncated']);
		}, 'export');
	}

	private function definition(): ExportDatasetDefinition
	{
		return new ExportDatasetDefinition(
			key: self::DATASET_KEY,
			label: 'Comments',
			group: 'Engagement',
			description: 'Export comments and moderation status (excluding comment_ip_hash).',
			pluginSlug: CommentsBundle::PLUGIN_SLUG,
			requiredPermission: 'ROLE_EDITOR',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('comment_target_id', 'Target Object ID', ExportFieldType::Int, sqlExpression: 'o.comment_target_id'),
				new ExportFieldDefinition('comment_author_name', 'Author Name', ExportFieldType::String, sqlExpression: 'o.comment_author_name'),
				new ExportFieldDefinition('comment_author_email', 'Author Email', ExportFieldType::String, sqlExpression: 'o.comment_author_email'),
				new ExportFieldDefinition('status', 'Status', ExportFieldType::Enum, enumValues: Comment::STATUSES, sqlExpression: 'o.publish_state'),
				new ExportFieldDefinition('comment_body_text', 'Body', ExportFieldType::String, sqlExpression: 'COALESCE(NULLIF(o.comment_body_text, \'\'), o.comment_body_html)'),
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
		$where = ['o.site_id = :siteId', "o.type = 'comment'"];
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
			$sqlTotal = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s o WHERE %s', $table, $whereSql), $params, $types);
			$limit = $isPreview ? max(1, $sampleLimit) : $def->maxRows;
		} else {
			$limit = $isPreview ? ExportRequest::PREVIEW_MAX_SCAN_ROWS : ExportRequest::MAX_SCAN_ROWS;
		}

		$rawRows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT o.id, o.comment_target_id, o.comment_author_name, o.comment_author_email,
				        o.publish_state, COALESCE(NULLIF(o.comment_body_text, ''), o.comment_body_html) AS body_text,
				        o.created_date
				 FROM %s o WHERE %s ORDER BY o.created_date DESC, o.id DESC LIMIT %d",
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
			$rows[] = [
				'id' => (int) $r['id'],
				'comment_target_id' => null !== $r['comment_target_id'] ? (int) $r['comment_target_id'] : null,
				'comment_author_name' => $r['comment_author_name'],
				'comment_author_email' => $r['comment_author_email'],
				'status' => (string) ($r['publish_state'] ?? Comment::STATUS_PENDING),
				'comment_body_text' => (string) ($r['body_text'] ?? ''),
				'created_at' => ExportProviderSupport::formatUtcTimestamp($r['created_date'] ?? null),
			];
		}

		return ['rows' => $rows, 'sqlTotal' => $sqlTotal, 'truncated' => $scanTruncated];
	}
}
