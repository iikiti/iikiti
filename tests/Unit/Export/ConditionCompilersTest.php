<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Export;

use Doctrine\DBAL\ArrayParameterType;
use iikiti\CMS\Export\Condition\ConditionTreeParser;
use iikiti\CMS\Export\Condition\InMemoryConditionEvaluator;
use iikiti\CMS\Export\Condition\SqlConditionCompiler;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;
use PHPUnit\Framework\TestCase;

final class ConditionCompilersTest extends TestCase
{
	public function testSqlCompilerGeneratesParameterizedPredicatesAndEscapesLike(): void
	{
		$dataset = new ExportDatasetDefinition(
			key: 'pages',
			label: 'Pages',
			group: 'Content',
			description: '',
			pluginSlug: null,
			requiredPermission: 'Page:read',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('path', 'Path', ExportFieldType::String, sqlExpression: 'o.page_path'),
				new ExportFieldDefinition('status', 'Status', ExportFieldType::Enum, enumValues: ['draft', 'published'], sqlExpression: 'o.publish_state'),
			],
		);

		$parser = new ConditionTreeParser();
		$tree = $parser->parse([
			'combinator' => 'and',
			'items' => [
				['field' => 'path', 'operator' => 'contains', 'value' => '50%_off\\'],
				['field' => 'status', 'operator' => 'in', 'value' => ['draft', 'published']],
			],
		], $dataset);

		self::assertNotNull($tree);
		$compiled = new SqlConditionCompiler()->compile($tree, $dataset);

		self::assertSame(
			"o.page_path ILIKE :exp_p0 ESCAPE '\\' AND o.publish_state IN (:exp_p1)",
			$compiled['sql'],
		);
		self::assertSame('%50\\%\\_off\\\\%', $compiled['params']['exp_p0']);
		self::assertSame(['draft', 'published'], $compiled['params']['exp_p1']);
		self::assertSame(ArrayParameterType::STRING, $compiled['types']['exp_p1']);
	}

	public function testInMemoryEvaluatorMatchesNestedConditions(): void
	{
		$dataset = new ExportDatasetDefinition(
			key: 'events',
			label: 'Events',
			group: 'Events',
			description: '',
			pluginSlug: null,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('title', 'Title', ExportFieldType::String),
				new ExportFieldDefinition('capacity', 'Capacity', ExportFieldType::Int),
				new ExportFieldDefinition('published', 'Published', ExportFieldType::Bool),
				new ExportFieldDefinition('start_at', 'Start At', ExportFieldType::Datetime),
			],
		);

		$parser = new ConditionTreeParser();
		$tree = $parser->parse([
			'combinator' => 'and',
			'items' => [
				['field' => 'published', 'operator' => 'eq', 'value' => true],
				[
					'combinator' => 'or',
					'items' => [
						['field' => 'title', 'operator' => 'contains', 'value' => 'SUMMIT'],
						['field' => 'capacity', 'operator' => 'gte', 'value' => 100],
					],
				],
				['field' => 'start_at', 'operator' => 'eq', 'value' => '2026-12-25'],
			],
		], $dataset);

		self::assertNotNull($tree);
		$eval = new InMemoryConditionEvaluator();

		self::assertTrue($eval->matches($tree, [
			'title' => 'Winter Summit',
			'capacity' => 20,
			'published' => true,
			'start_at' => '2026-12-25T15:30:00+00:00',
		], $dataset));

		self::assertFalse($eval->matches($tree, [
			'title' => 'Small Meetup',
			'capacity' => 20,
			'published' => true,
			'start_at' => '2026-12-25T15:30:00+00:00',
		], $dataset));
	}

	public function testDateOnlyHalfOpenBoundariesMatchBetweenSqlAndInMemory(): void
	{
		$dataset = new ExportDatasetDefinition(
			key: 'events',
			label: 'Events',
			group: 'Events',
			description: '',
			pluginSlug: null,
			requiredPermission: 'ROLE_SITE_MANAGER',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('start_at', 'Start At', ExportFieldType::Datetime, sqlExpression: 'o.evt_start_at'),
			],
		);

		$parser = new ConditionTreeParser();
		$compiler = new SqlConditionCompiler();
		$eval = new InMemoryConditionEvaluator();

		$ltTree = $parser->parse(['combinator' => 'and', 'items' => [['field' => 'start_at', 'operator' => 'lt', 'value' => '2026-12-10']]], $dataset);
		self::assertNotNull($ltTree);
		$ltSql = $compiler->compile($ltTree, $dataset);
		self::assertSame('o.evt_start_at < :exp_p0', $ltSql['sql']);
		self::assertSame('2026-12-10 00:00:00', $ltSql['params']['exp_p0']);
		self::assertTrue($eval->matches($ltTree, ['start_at' => '2026-12-09T23:59:59+00:00'], $dataset));
		self::assertFalse($eval->matches($ltTree, ['start_at' => '2026-12-10T00:00:00+00:00'], $dataset));
		self::assertFalse($eval->matches($ltTree, ['start_at' => ''], $dataset));

		$gtTree = $parser->parse(['combinator' => 'and', 'items' => [['field' => 'start_at', 'operator' => 'gt', 'value' => '2026-12-10']]], $dataset);
		self::assertNotNull($gtTree);
		$gtSql = $compiler->compile($gtTree, $dataset);
		self::assertSame('o.evt_start_at >= :exp_p0', $gtSql['sql']);
		self::assertSame('2026-12-11 00:00:00', $gtSql['params']['exp_p0']);
		self::assertFalse($eval->matches($gtTree, ['start_at' => '2026-12-10T23:59:59+00:00'], $dataset));
		self::assertTrue($eval->matches($gtTree, ['start_at' => '2026-12-11T00:00:00+00:00'], $dataset));

		$neqTree = $parser->parse(['combinator' => 'and', 'items' => [['field' => 'start_at', 'operator' => 'neq', 'value' => '2026-12-10']]], $dataset);
		self::assertNotNull($neqTree);
		self::assertTrue($eval->matches($neqTree, ['start_at' => ''], $dataset));
		self::assertTrue($eval->matches($neqTree, ['start_at' => null], $dataset));
		self::assertFalse($eval->matches($neqTree, ['start_at' => '2026-12-10T12:00:00+00:00'], $dataset));
	}
}
