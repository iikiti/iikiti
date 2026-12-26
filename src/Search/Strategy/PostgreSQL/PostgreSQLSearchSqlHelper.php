<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Strategy\PostgreSQL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchService;

/**
 * Shared SQL helper for PostgreSQL search engines (lexical and hybrid).
 *
 * Centralizes identifier/language validation, security predicates (tenant site
 * isolation, digital asset grants, effective privacy including `make_private`
 * expiry, object-type allowlisting), JSONB filter binding, and headline/JSONB
 * helpers so lexical and semantic branches enforce identical access rules.
 */
final class PostgreSQLSearchSqlHelper
{
	/** @var list<string> */
	public const SAFE_OBJECT_COLUMNS = [
		'id',
		'type',
		'site_id',
		'creator_id',
		'created_date',
		'asset_title',
		'asset_mime_type',
		'asset_original_name',
		'asset_visibility',
		'asset_processing_status',
		'asset_license_notes',
		'folder_name',
		'collection_name',
		'tag_name',
	];

	public const HEADLINE_START_SENTINEL = '__IIKITI_HL_START__';
	public const HEADLINE_END_SENTINEL = '__IIKITI_HL_END__';

	public function assertSafeObjectColumn(string $column): string
	{
		$normalized = strtolower(trim($column));
		if (!in_array($normalized, self::SAFE_OBJECT_COLUMNS, true)) {
			throw new \InvalidArgumentException(sprintf('Search index column "%s" is not in the safe column allowlist.', $column));
		}

		return $normalized;
	}

	public function assertSafeFieldName(string $name): string
	{
		$trimmed = trim($name);
		if (1 !== preg_match('/^[a-zA-Z0-9_]{1,64}$/', $trimmed)) {
			throw new \InvalidArgumentException(sprintf('Search index field name "%s" contains invalid characters.', $name));
		}

		return $trimmed;
	}

	public function escapeLikePattern(string $value): string
	{
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
	}

	public function formatHeadline(?string $raw): string
	{
		if (null === $raw || '' === $raw) {
			return '';
		}

		$escaped = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return str_replace(
			[self::HEADLINE_START_SENTINEL, self::HEADLINE_END_SENTINEL],
			['<mark>', '</mark>'],
			$escaped,
		);
	}

	public function resolveSchemaPrefix(string $schema): string
	{
		$trimmed = trim($schema);
		if ('' === $trimmed) {
			return '';
		}

		if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmed)) {
			throw new \InvalidArgumentException(sprintf('Invalid PostgreSQL schema identifier "%s".', $schema));
		}

		return $trimmed.'.';
	}

	public function getIndexTableName(SearchIndex $config, string $schema): string
	{
		$slug = $this->sanitizeIdentifier($config->getSlug());

		return $this->resolveSchemaPrefix($schema).'search_'.$slug;
	}

	public function sanitizeIdentifier(string $value): string
	{
		$sanitized = preg_replace('/[^a-zA-Z0-9_]+/', '_', strtolower($value));

		return is_string($sanitized) ? trim($sanitized, '_') : '';
	}

	public function sanitizeLanguage(?string $language, string $fallback = 'english'): string
	{
		$candidate = strtolower(trim((string) $language));
		if ('' !== $candidate && 1 === preg_match('/^[a-z][a-z0-9_]{0,31}$/', $candidate)) {
			return $candidate;
		}

		return $fallback;
	}

	public function tableExists(Connection $connection, string $tableName): bool
	{
		try {
			$result = $connection->fetchOne('SELECT to_regclass(:table) IS NOT NULL', ['table' => $tableName]);

			return in_array($result, [true, 1, '1', 't', 'true'], true);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Build SQL WHERE clauses enforcing tenant isolation, digital asset grants
	 * and visibility (`make_private` expiry aware), object-type allowlists,
	 * and query-time JSONB filters.
	 *
	 * @param array<string,mixed> $boundParams
	 */
	public function buildSecurityAndFilterClause(
		SearchParams $params,
		string $indexedAlias,
		string $schema,
		array &$boundParams,
	): string {
		$prefix = $this->resolveSchemaPrefix($schema);
		$clauses = [];

		$nowIso = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$assetVisibilityClause = "(:include_private_assets = TRUE OR (asset_object.asset_visibility = 'public' AND NOT (asset_object.asset_expires_at IS NOT NULL AND asset_object.asset_expires_at <= :asset_now AND asset_object.asset_expiry_action = 'make_private')))";

		if (!$params->includeAllSites) {
			$boundParams['include_private_assets'] = $params->includePrivateAssets;
			$boundParams['asset_now'] = $nowIso;
			$boundParams['asset_site_id'] = $params->assetSiteId ?? -1;
			$clauses[] = sprintf(
				"(CASE WHEN lower(%s.object_type) IN ('uploadeddigitalasset', 'externaldigitalasset') THEN EXISTS (SELECT 1 FROM %sobject_lookup asset_object INNER JOIN %sdigital_asset_site_grants site_grant ON site_grant.asset_id = asset_object.id WHERE asset_object.id = %s.object_id AND site_grant.site_id = :asset_site_id AND %s) ELSE EXISTS (SELECT 1 FROM %sobject_lookup site_object WHERE site_object.id = %s.object_id AND site_object.site_id = :asset_site_id) END)",
				$indexedAlias,
				$prefix,
				$prefix,
				$indexedAlias,
				$assetVisibilityClause,
				$prefix,
				$indexedAlias,
			);

			$deniedPlaceholders = [];
			foreach (SearchService::SENSITIVE_DENIED_TYPES as $i => $deniedType) {
				$paramKey = 'denied_type_'.$i;
				$deniedPlaceholders[] = ':'.$paramKey;
				$boundParams[$paramKey] = $deniedType;
			}
			$clauses[] = sprintf('lower(%s.object_type) NOT IN (%s)', $indexedAlias, implode(', ', $deniedPlaceholders));
		} else {
			$clauses[] = sprintf("lower(%s.object_type) <> 'apitoken'", $indexedAlias);
			if (!$params->includePrivateAssets) {
				$boundParams['include_private_assets'] = false;
				$boundParams['asset_now'] = $nowIso;
				$clauses[] = sprintf(
					"(lower(%s.object_type) NOT IN ('uploadeddigitalasset', 'externaldigitalasset') OR EXISTS (SELECT 1 FROM %sobject_lookup asset_object WHERE asset_object.id = %s.object_id AND %s))",
					$indexedAlias,
					$prefix,
					$indexedAlias,
					$assetVisibilityClause,
				);
			}
		}

		if (null !== $params->allowedTypes) {
			if ([] === $params->allowedTypes) {
				$clauses[] = '1 = 0';
			} else {
				$typePlaceholders = [];
				foreach ($params->allowedTypes as $i => $allowedType) {
					$paramKey = 'allowed_type_'.$i;
					$typePlaceholders[] = ':'.$paramKey;
					$boundParams[$paramKey] = strtolower(trim($allowedType));
				}
				$clauses[] = sprintf('lower(%s.object_type) IN (%s)', $indexedAlias, implode(', ', $typePlaceholders));
			}
		}

		// Enforce per-section / intranet access control for pages and DAM assets
		if ($params->applySectionAccess && !$params->viewerIsSiteAdmin) {
			$boundParams['sec_viewer_auth'] = $params->viewerAuthenticated;

			$viewerGroupMatchSql = 'FALSE';
			if ($params->viewerAuthenticated && [] !== $params->viewerGroupIds) {
				$vgPlaceholders = [];
				foreach ($params->viewerGroupIds as $i => $gid) {
					$k = 'sec_vg_'.$i;
					$vgPlaceholders[] = ':'.$k;
					$boundParams[$k] = $gid;
				}
				$vgIn = implode(', ', $vgPlaceholders);
				$viewerGroupMatchSql = sprintf(
					'EXISTS (SELECT 1 FROM %ssection_effective_access_groups seag WHERE seag.object_id = sea.object_id AND seag.group_id IN (%s))',
					$prefix,
					$vgIn,
				);
			}

			$siteDefaultAllows = 'public' === $params->siteDefaultAccessMode ||
				('authenticated' === $params->siteDefaultAccessMode && $params->viewerAuthenticated) ||
				('restricted' === $params->siteDefaultAccessMode && $params->viewerAuthenticated && [] !== array_intersect($params->viewerGroupIds, $params->siteDefaultGroupIds));
			$siteDefaultSql = $siteDefaultAllows ? 'TRUE' : 'FALSE';

			$pageAccessSql = sprintf(
				"(CASE WHEN lower(%s.object_type) = 'page' THEN COALESCE((SELECT CASE WHEN sea.effective_mode = 'public' THEN TRUE WHEN sea.effective_mode = 'authenticated' THEN :sec_viewer_auth WHEN sea.effective_mode = 'restricted' THEN (:sec_viewer_auth AND %s) ELSE %s END FROM %ssection_effective_access sea WHERE sea.object_id = %s.object_id), %s) ELSE TRUE END)",
				$indexedAlias,
				$viewerGroupMatchSql,
				$siteDefaultSql,
				$prefix,
				$indexedAlias,
				$siteDefaultSql,
			);
			$clauses[] = $pageAccessSql;

			$assetFolderAccessSql = sprintf(
				"(CASE WHEN lower(%s.object_type) IN ('uploadeddigitalasset', 'externaldigitalasset') THEN COALESCE((SELECT CASE WHEN sea.effective_mode = 'public' THEN TRUE WHEN sea.effective_mode = 'authenticated' THEN :sec_viewer_auth WHEN sea.effective_mode = 'restricted' THEN (:sec_viewer_auth AND %s) ELSE %s END FROM %sobject_lookup ao LEFT JOIN %ssection_effective_access sea ON sea.object_id = ao.asset_folder_id WHERE ao.id = %s.object_id), %s) ELSE TRUE END)",
				$indexedAlias,
				$viewerGroupMatchSql,
				$siteDefaultSql,
				$prefix,
				$prefix,
				$indexedAlias,
				$siteDefaultSql,
			);
			$clauses[] = $assetFolderAccessSql;
		}

		$filterIndex = 0;
		foreach ($params->filters as $filterName => $filterValue) {
			if ('' === trim($filterName) || !is_scalar($filterValue)) {
				continue;
			}
			$keyParam = 'fkey_'.$filterIndex;
			$valParam = 'fval_'.$filterIndex;
			$clauses[] = sprintf('%s.data ->> :%s = :%s', $indexedAlias, $keyParam, $valParam);
			$boundParams[$keyParam] = $filterName;
			$boundParams[$valParam] = (string) $filterValue;
			++$filterIndex;
		}

		// Exclude hidden merchandising targets and eligible pinned targets (to prevent duplicates).
		if ([] !== $params->merchandisingExcludedTargets) {
			$excludeClauses = [];
			foreach ($params->merchandisingExcludedTargets as $i => $target) {
				$objectType = strtolower(trim($target['objectType']));
				$objectId = $target['objectId'];
				if ('' === $objectType || $objectId <= 0) {
					continue;
				}
				$tk = 'merch_ex_t_'.$i;
				$ik = 'merch_ex_id_'.$i;
				$excludeClauses[] = sprintf('(lower(%s.object_type) = :%s AND %s.object_id = :%s)', $indexedAlias, $tk, $indexedAlias, $ik);
				$boundParams[$tk] = $objectType;
				$boundParams[$ik] = $objectId;
			}
			if ([] !== $excludeClauses) {
				$clauses[] = 'NOT ('.implode(' OR ', $excludeClauses).')';
			}
		}

		return ' AND '.implode(' AND ', $clauses);
	}

	/**
	 * Build a parameterized PostgreSQL `tsquery` expression incorporating any
	 * query-time synonym token groups from {@see SearchParams::$merchandisingPlan}.
	 *
	 * @param array<string,mixed> $boundParams
	 */
	public function buildTsQueryExpression(
		SearchParams $params,
		string $language,
		array &$boundParams,
		string $queryParamName = 'query',
		?string $queryValue = null,
	): string {
		$safeLang = $this->sanitizeLanguage($language);
		$groups = $params->merchandisingPlan instanceof \iikiti\CMS\Search\Merchandising\SearchMerchandisingPlan
			? $params->merchandisingPlan->synonymTokenGroups
			: [];

		if ([] === $groups) {
			if (null !== $queryValue) {
				$boundParams[$queryParamName] = $queryValue;
			}
			$func = 'websearch_to_tsquery' === $params->queryType ? 'WEBSEARCH_TO_TSQUERY' : 'PLAINTO_TSQUERY';

			return sprintf("%s('%s', :%s)", $func, $safeLang, $queryParamName);
		}

		$groupExpressions = [];
		foreach ($groups as $gi => $alternatives) {
			$altExpressions = [];
			foreach ($alternatives as $ai => $term) {
				$trimmed = trim($term);
				if ('' === $trimmed) {
					continue;
				}
				$paramKey = sprintf('merch_syn_g%d_a%d', $gi, $ai);
				$boundParams[$paramKey] = $trimmed;
				$tsFunc = str_contains($trimmed, ' ') ? 'PHRASETO_TSQUERY' : 'PLAINTO_TSQUERY';
				$altExpressions[] = sprintf("%s('%s', :%s)", $tsFunc, $safeLang, $paramKey);
			}
			if ([] !== $altExpressions) {
				$groupExpressions[] = count($altExpressions) === 1
					? $altExpressions[0]
					: '('.implode(' || ', $altExpressions).')';
			}
		}

		if ([] === $groupExpressions) {
			if (null !== $queryValue) {
				$boundParams[$queryParamName] = $queryValue;
			}
			$func = 'websearch_to_tsquery' === $params->queryType ? 'WEBSEARCH_TO_TSQUERY' : 'PLAINTO_TSQUERY';

			return sprintf("%s('%s', :%s)", $func, $safeLang, $queryParamName);
		}

		return '('.implode(' && ', $groupExpressions).')';
	}

	/**
	 * Build a parameterized SQL CASE multiplier expression for boost/demote
	 * merchandising rules using explicit `$typeExpr` and `$idExpr` SQL expressions.
	 *
	 * @param array<string,mixed> $boundParams
	 */
	public function buildBoostMultiplierExpression(
		SearchParams $params,
		string $typeExpr,
		string $idExpr,
		array &$boundParams,
	): string {
		$multipliers = $params->merchandisingPlan instanceof \iikiti\CMS\Search\Merchandising\SearchMerchandisingPlan
			? $params->merchandisingPlan->boostMultipliers
			: [];
		if ([] === $multipliers) {
			return '1.0';
		}

		$cases = [];
		$i = 0;
		foreach ($multipliers as $objKey => $weight) {
			$sep = strrpos($objKey, ':');
			if (false === $sep) {
				continue;
			}
			$objectType = strtolower(trim(substr($objKey, 0, $sep)));
			$objectId = (int) substr($objKey, $sep + 1);
			if ('' === $objectType || $objectId <= 0) {
				continue;
			}
			$clamped = max(0.05, min(10.0, $weight));
			$tk = 'merch_b_t_'.$i;
			$ik = 'merch_b_id_'.$i;
			$wk = 'merch_b_w_'.$i;
			$boundParams[$tk] = $objectType;
			$boundParams[$ik] = $objectId;
			$boundParams[$wk] = sprintf('%.6F', $clamped);
			$cases[] = sprintf('WHEN lower(%s) = :%s AND %s = :%s THEN CAST(:%s AS double precision)', $typeExpr, $tk, $idExpr, $ik, $wk);
			++$i;
		}

		if ([] === $cases) {
			return '1.0';
		}

		return '(CASE '.implode(' ', $cases).' ELSE 1.0 END)';
	}

	/**
	 * Build a safe ts_headline() expression over non-secret stored JSONB display fields.
	 */
	public function buildHeadlineExpression(
		SearchIndex $config,
		string $language,
		string $tsQueryExpr,
		string $indexedAlias = 'indexed',
	): string {
		$safeLang = $this->sanitizeLanguage($language);
		$parts = [];
		foreach ($config->getFields() as $field) {
			$name = $field->getName();
			if ('extracted_text' === $field->getSource() || in_array($name, ['id', 'created_date', 'type', 'asset_content'], true)) {
				continue;
			}
			if (1 !== preg_match('/^[a-zA-Z0-9_]{1,64}$/', $name)) {
				continue;
			}
			$parts[] = sprintf("COALESCE(%s.data->>'%s', '')", $indexedAlias, $name);
		}

		if ([] === $parts) {
			return "''";
		}

		$textExpr = sprintf("NULLIF(trim(concat_ws(' ', %s)), '')", implode(', ', $parts));

		return sprintf(
			"COALESCE(ts_headline('%s', COALESCE(%s, ''), %s, 'MaxWords=35, MinWords=15, ShortWord=3, HighlightAll=FALSE, StartSel=%s, StopSel=%s'), '')",
			$safeLang,
			$textExpr,
			$tsQueryExpr,
			self::HEADLINE_START_SENTINEL,
			self::HEADLINE_END_SENTINEL,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function parseJsonb(?string $json): array
	{
		if (null === $json || '' === $json) {
			return [];
		}

		try {
			$decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

			return is_array($decoded) ? $decoded : [];
		} catch (\JsonException) {
			return [];
		}
	}

	/**
	 * Infer DBAL parameter types so booleans (`false` -> `ParameterType::BOOLEAN`)
	 * and integers bind safely on PostgreSQL instead of defaulting to PDO strings.
	 *
	 * @param array<string,mixed> $boundParams
	 *
	 * @return array<string,ParameterType>
	 */
	public function resolveParameterTypes(array $boundParams): array
	{
		$types = [];
		foreach ($boundParams as $key => $value) {
			if (is_bool($value)) {
				$types[$key] = ParameterType::BOOLEAN;
			} elseif (is_int($value)) {
				$types[$key] = ParameterType::INTEGER;
			} else {
				$types[$key] = ParameterType::STRING;
			}
		}

		return $types;
	}
}
