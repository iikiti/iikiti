<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Web\BlockEditor\Usage\BlockTreeWalker;

/**
 * Scans templates (`blocks`, `blocks_draft`) and object `dynamic_blocks` /
 * `dynamic_blocks_draft` for `query` blocks targeting `ct_<slug>`, using a SQL
 * prefilter so only candidate rows are decoded.
 */
final readonly class QueryBlockReferenceScanner
{
	public const MAX_REFERENCES = 200;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @param list<string> $affectedFields
	 *
	 * @return array{
	 *   references: list<array<string, mixed>>,
	 *   truncated: bool,
	 *   fieldReferenceCounts: array<string, int>
	 * }
	 */
	public function scan(ContentTypeDefinition $definition, array $affectedFields = []): array
	{
		$fn = function () use ($definition, $affectedFields): array {
			$logicalType = $definition->getLogicalObjectType();
			$ctSiteId = (int) $definition->getSiteId();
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
					"SELECT o.id AS object_id, o.type AS object_type, o.site_id, op.name AS prop_name, op.value
					 FROM %s op
					 INNER JOIN %s o ON o.id = op.object_id
					 WHERE op.name IN ('blocks', 'blocks_draft', 'dynamic_blocks', 'dynamic_blocks_draft')
					   AND op.value::text LIKE :needle ESCAPE '\\'%s
					 ORDER BY o.id ASC",
					$propsTable,
					$objectsTable,
					$siteClause,
				),
				$params,
			);

			$affectedSet = array_fill_keys($affectedFields, true);
			$references = [];
			$fieldReferenceCounts = [];
			$truncated = false;

			foreach ($rows as $row) {
				if (count($references) >= self::MAX_REFERENCES) {
					$truncated = true;
					break;
				}
				$decoded = is_string($row['value']) ? json_decode($row['value'], true) : $row['value'];
				if (!is_array($decoded)) {
					continue;
				}
				$contextType = 'template' === strtolower((string) $row['object_type']) ? 'template' : 'object';
				$contextId = (int) $row['object_id'];
				$siteId = (int) $row['site_id'];
				$propName = (string) $row['prop_name'];
				$isDraft = str_ends_with($propName, '_draft');

				foreach ($decoded as $slotKey => $nodes) {
					if (!is_array($nodes)) {
						continue;
					}
					$nodeList = array_is_list($nodes) ? $nodes : [$nodes];
					BlockTreeWalker::walk($nodeList, function (array $node, string $path) use (
						$logicalType,
						$contextType,
						$contextId,
						$siteId,
						$isDraft,
						$slotKey,
						$affectedSet,
						&$references,
						&$fieldReferenceCounts,
						&$truncated,
					): bool {
						if (count($references) >= self::MAX_REFERENCES) {
							$truncated = true;

							return false;
						}
						if ('query' !== strtolower((string) ($node['type'] ?? ''))) {
							return true;
						}
						$content = $node['content'] ?? null;
						if (is_string($content)) {
							$content = json_decode($content, true);
						}
						if (!is_array($content) || ($content['objectType'] ?? null) !== $logicalType) {
							return true;
						}

						$referencedFields = $this->extractReferencedFields($node, $content);
						foreach ($referencedFields as $f) {
							if ([] === $affectedSet || isset($affectedSet[$f])) {
								$fieldReferenceCounts[$f] = ($fieldReferenceCounts[$f] ?? 0) + 1;
							}
						}

						$references[] = [
							'contextType' => $contextType,
							'contextId' => $contextId,
							'siteId' => $siteId,
							'draft' => $isDraft,
							'path' => (string) $slotKey.'.'.$path,
							'fields' => $referencedFields,
						];

						return true;
					});
				}
			}

			return [
				'references' => $references,
				'truncated' => $truncated,
				'fieldReferenceCounts' => $fieldReferenceCounts,
			];
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.content_schema.impact.refs', $fn, 'content') : $fn();
	}

	/**
	 * @param array<string, mixed> $queryNode
	 * @param array<string, mixed> $content
	 *
	 * @return list<string>
	 */
	private function extractReferencedFields(array $queryNode, array $content): array
	{
		$fields = [];
		foreach ((array) ($content['filters'] ?? []) as $filter) {
			if (is_array($filter) && is_string($filter['field'] ?? null) && '' !== $filter['field']) {
				$fields[$this->normalizeFieldRef($filter['field'])] = true;
			}
		}
		foreach ((array) ($content['orderBy'] ?? []) as $order) {
			if (is_array($order) && is_string($order['field'] ?? null) && '' !== $order['field']) {
				$fields[$this->normalizeFieldRef($order['field'])] = true;
			}
		}

		// Walk child nodes for `properties.<field>` and `property.<field>` bindings.
		$children = $queryNode['children'] ?? null;
		if (is_array($children)) {
			BlockTreeWalker::walk(array_values($children), function (array $child) use (&$fields): void {
				$this->collectBindingsRecursive($child, $fields);
			});
		}

		return array_keys($fields);
	}

	/**
	 * @param array<string, true> $fields
	 */
	private function collectBindingsRecursive(mixed $value, array &$fields): void
	{
		if (is_string($value)) {
			if (1 === preg_match('/^(?:properties|property)\.([a-z][a-z0-9_]{0,63})$/', $value, $m)) {
				$fields[$m[1]] = true;
			}

			return;
		}
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				if ('children' === $k) {
					continue;
				}
				$this->collectBindingsRecursive($v, $fields);
			}
		}
	}

	private function normalizeFieldRef(string $ref): string
	{
		if (1 === preg_match('/^(?:properties|property)\.([a-z][a-z0-9_]{0,63})$/', $ref, $m)) {
			return $m[1];
		}

		return $ref;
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
