<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\Revision\Target\SiteHomeRevisionTarget;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * SQL prefilter for site-wide Search & Replace.
 *
 * Scans only `object_properties` rows that hold editable block trees or
 * settings, scoped to the active site plus global (`site_id = 0`) templates.
 */
final readonly class SearchReplaceCandidateFinder
{
	private const PROPERTY_NAMES = [
		'blocks_draft',
		'blocks',
		'dynamic_blocks_draft',
		'dynamic_blocks',
		'settings_draft',
		'settings',
	];

	private const UNCACHED_REGEX_CAP = 500;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private TextMatcher $matcher,
	) {
	}

	/**
	 * @return list<array{type:string, id:int}>
	 */
	public function findCandidates(int $siteId, string $search, bool $regex): array
	{
		$objects = $this->tableNames->resolve('object_lookup');
		$props = $this->tableNames->resolve('object_properties');

		$hint = $regex ? $this->matcher->extractRegexLiteralHint($search) : $search;
		$params = [
			'siteId' => $siteId,
			'names' => self::PROPERTY_NAMES,
		];
		$types = [
			'names' => ArrayParameterType::STRING,
		];

		$likeClause = '';
		$limitClause = '';
		if (null !== $hint && '' !== $hint) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $hint);
			$likeClause = " AND p.value::text ILIKE :pattern ESCAPE '\\'";
			$params['pattern'] = '%'.$escaped.'%';
		} elseif ($regex) {
			$limitClause = ' LIMIT '.self::UNCACHED_REGEX_CAP;
		}

		$sql = sprintf(
			'SELECT DISTINCT o.id, LOWER(o.type) AS object_type, o.site_id FROM %s o '.
			'INNER JOIN %s p ON p.object_id = o.id '.
			"WHERE p.name IN (:names) AND (o.site_id = :siteId OR (LOWER(o.type) IN ('template', 'reusableblock') AND o.site_id = 0))%s ".
			'ORDER BY o.id ASC%s',
			$objects,
			$props,
			$likeClause,
			$limitClause,
		);

		$rows = $this->connection->fetchAllAssociative($sql, $params, $types);
		$candidates = [];
		foreach ($rows as $row) {
			$objType = (string) ($row['object_type'] ?? '');
			$revType = match ($objType) {
				'template' => 'template',
				'reusableblock' => 'reusable_block',
				'site' => SiteHomeRevisionTarget::TYPE,
				default => 'object',
			};
			$candidates[] = ['type' => $revType, 'id' => (int) $row['id']];
		}

		return $candidates;
	}
}
