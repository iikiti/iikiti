<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Reference;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;

/**
 * Scans `Template` assignment rules (`op.name = 'assignments'`) for
 * `ObjectTypeRule` entries matching `ct_<slug>`.
 */
final readonly class TemplateRuleReferenceProvider implements SchemaReferenceProviderInterface
{
	public const MAX_REFERENCES = 200;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'template_rules';
	}

	#[\Override]
	public function findReferences(ContentTypeDefinition $ct, array $affectedFields = []): array
	{
		$logicalType = $ct->getLogicalObjectType();
		$ctSiteId = (int) $ct->getSiteId();
		$needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $logicalType).'%';

		$objectsTable = $this->resolveObjectsTable();
		$propsTable = $this->tableNames->resolve('object_properties');
		$siteClause = $ctSiteId > 0 ? ' AND (o.site_id = :siteId OR o.site_id = 0)' : '';
		$params = ['needle' => $needle];
		if ($ctSiteId > 0) {
			$params['siteId'] = $ctSiteId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT o.id AS object_id, o.site_id, op.value
				 FROM %s op
				 INNER JOIN %s o ON o.id = op.object_id
				 WHERE o.type = 'template'
				   AND op.name = 'assignments'
				   AND op.value::text LIKE :needle ESCAPE '\\'%s
				 ORDER BY o.id ASC
				 LIMIT %d",
				$propsTable,
				$objectsTable,
				$siteClause,
				self::MAX_REFERENCES + 1,
			),
			$params,
		);

		$references = [];
		$truncated = false;
		foreach ($rows as $row) {
			if (count($references) >= self::MAX_REFERENCES) {
				$truncated = true;
				break;
			}
			$decoded = is_string($row['value']) ? json_decode($row['value'], true) : $row['value'];
			if (!is_array($decoded) || !$this->matchesObjectTypeRule($decoded, $logicalType)) {
				continue;
			}
			$references[] = [
				'contextType' => 'template',
				'contextId' => (int) $row['object_id'],
				'siteId' => (int) $row['site_id'],
				'rule' => 'object_type',
				'fields' => [],
			];
		}

		return [
			'references' => $references,
			'truncated' => $truncated,
			'fieldReferenceCounts' => [],
		];
	}

	/**
	 * @param array<int|string, mixed> $node
	 */
	private function matchesObjectTypeRule(array $node, string $logicalType): bool
	{
		if ('object_type' === ($node['rule'] ?? null) && is_array($node['config'] ?? null)) {
			$type = (string) ($node['config']['type'] ?? '');
			if (strtolower($type) === strtolower($logicalType)) {
				return true;
			}
		}
		foreach ($node as $v) {
			if (is_array($v) && $this->matchesObjectTypeRule($v, $logicalType)) {
				return true;
			}
		}

		return false;
	}

	private function resolveObjectsTable(): string
	{
		try {
			$table = $this->tableNames->resolve('objects');
			$this->connection->fetchOne(sprintf('SELECT 1 FROM %s LIMIT 0', $table));

			return $table;
		} catch (\Throwable) {
			return $this->tableNames->resolve('object_lookup');
		}
	}
}
