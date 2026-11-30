<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Expression;

use iikiti\CMS\Query\DatabasePlatform\DatabasePlatformStrategyInterface;
use iikiti\CMS\Query\Expression\ExpressionInterface;
use iikiti\CMS\Query\Expression\FunctionExpression;
use iikiti\CMS\Query\Expression\RawExpression;
use iikiti\CMS\Query\ExpressionBuilder;
use iikiti\CMS\Query\ParameterBag;

/**
 * FTS-specific expression helpers built on the query builder's expression API.
 *
 * Generates PostgreSQL full-text search constructs (to_tsvector, setweight,
 * ts_rank, ts_headline) using the platform strategy's function catalog.
 */
final class SearchExpressionBuilder
{
	private const WEIGHT_MAP = ['A', 'B', 'C', 'D'];

	/** @var list<string> */
	private const HEADLINE_OPTIONS = [
		'StartSel', 'StopSel', 'MaxWords', 'MinWords', 'ShortWord', 'HighlightAll', 'MaxFragments', 'FragmentDelimiter',
	];

	public function __construct(
		private readonly ExpressionBuilder $expr,
		private readonly DatabasePlatformStrategyInterface $platform,
	) {
	}

	/**
	 * Build a weighted tsvector from multiple column expressions.
	 *
	 * @param list<array{weight:int, column:string|ExpressionInterface}> $fieldWeights
	 * @param string                                                     $config       PostgreSQL text search configuration (e.g. 'english')
	 */
	public function toTsVector(array $fieldWeights, string $config = 'english'): RawExpression
	{
		$safeConfig = $this->assertSafeConfig($config);
		$parts = [];
		$bag = new ParameterBag();

		foreach ($fieldWeights as $item) {
			$weight = self::WEIGHT_MAP[max(0, min($item['weight'], 4) - 1)];
			$column = $item['column'];
			$columnSql = $column instanceof ExpressionInterface ? (string) $column : $this->assertSafeColumn($column);

			$parts[] = sprintf(
				"setweight(to_tsvector('%s', COALESCE(%s::text, '')), '%s')",
				$safeConfig,
				$columnSql,
				$weight
			);
		}

		$sql = [] === $parts ? sprintf("to_tsvector('%s', '')", $safeConfig) : implode(' || ', $parts);

		return $this->expr->raw($sql, $bag);
	}

	/**
	 * Build a ts_rank SQL expression for ordering by relevance.
	 */
	public function tsRank(string $vectorColumn, string $tsQueryExpr): string
	{
		$func = $this->platform->resolveFunction('ts_rank');

		return sprintf('%s(%s, %s)', $func, $this->assertSafeColumn($vectorColumn), $tsQueryExpr);
	}

	/**
	 * Build a ts_headline expression for highlighting search matches.
	 *
	 * @param array<string,mixed> $options
	 */
	public function tsHeadline(string $column, string $tsQueryExpr, string $config = 'english', array $options = []): string
	{
		$func = $this->platform->resolveFunction('ts_headline');
		$safeColumn = $this->assertSafeColumn($column);
		$safeConfig = $this->assertSafeConfig($config);

		$opts = sprintf('Config=%s', $safeConfig);
		foreach ($options as $key => $value) {
			if (!in_array($key, self::HEADLINE_OPTIONS, true)) {
				throw new \InvalidArgumentException(sprintf('Unsupported ts_headline option "%s".', $key));
			}
			if (is_bool($value)) {
				$formatted = $value ? 'true' : 'false';
			} elseif (is_int($value) || is_float($value)) {
				$formatted = (string) $value;
			} elseif (is_string($value)) {
				$escaped = str_replace(['\\', "'", ','], ['\\\\', "\\'", ''], $value);
				$formatted = $escaped;
			} else {
				throw new \InvalidArgumentException(sprintf('Invalid ts_headline option value for "%s".', $key));
			}
			$opts .= sprintf(', %s=%s', $key, $formatted);
		}

		$sqlLiteral = str_replace("'", "''", $opts);

		return sprintf("%s(%s, %s, '%s')", $func, $safeColumn, $tsQueryExpr, $sqlLiteral);
	}

	private function assertSafeConfig(string $config): string
	{
		if (1 !== preg_match('/^[a-z][a-z0-9_]{0,31}$/', $config)) {
			throw new \InvalidArgumentException(sprintf('Invalid PostgreSQL text search config "%s".', $config));
		}

		return $config;
	}

	private function assertSafeColumn(string $column): string
	{
		if (1 !== preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*(?:::[a-z_][a-z0-9_]*)?$/', $column)) {
			throw new \InvalidArgumentException(sprintf('Invalid SQL column identifier "%s".', $column));
		}

		return $column;
	}

	/**
	 * Build a to_tsquery function call expression.
	 */
	public function tsQuery(string $query, string $config = 'english', string $parser = 'plain'): FunctionExpression
	{
		$funcName = match ($parser) {
			'websearch' => 'websearchToTsquery',
			'raw' => 'toTsquery',
			default => 'plaintoTsquery',
		};

		return $this->expr->func($funcName, $this->expr->param($config), $this->expr->param($query));
	}

	/**
	 * Build a concatenation of tsvector expressions.
	 */
	public function concatTsVectors(string ...$vectors): string
	{
		return implode(' || ', $vectors);
	}

	public function getExpressionBuilder(): ExpressionBuilder
	{
		return $this->expr;
	}
}
