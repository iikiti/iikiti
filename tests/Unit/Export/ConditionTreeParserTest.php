<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Export;

use iikiti\CMS\Export\Condition\ConditionTreeParser;
use iikiti\CMS\Export\Condition\InvalidExportConditionException;
use iikiti\CMS\Export\Contract\ExportDatasetDefinition;
use iikiti\CMS\Export\Contract\ExportFieldDefinition;
use iikiti\CMS\Export\Contract\ExportFieldType;
use PHPUnit\Framework\TestCase;

final class ConditionTreeParserTest extends TestCase
{
	private ExportDatasetDefinition $dataset;
	private ConditionTreeParser $parser;

	protected function setUp(): void
	{
		$this->parser = new ConditionTreeParser();
		$this->dataset = new ExportDatasetDefinition(
			key: 'test',
			label: 'Test',
			group: 'Test',
			description: '',
			pluginSlug: null,
			requiredPermission: 'ROLE_EDITOR',
			siteScoped: true,
			fields: [
				new ExportFieldDefinition('id', 'ID', ExportFieldType::Int, sqlExpression: 'o.id'),
				new ExportFieldDefinition('title', 'Title', ExportFieldType::String, sqlExpression: 'o.title'),
				new ExportFieldDefinition('status', 'Status', ExportFieldType::Enum, enumValues: ['draft', 'published'], sqlExpression: 'o.status'),
				new ExportFieldDefinition('active', 'Active', ExportFieldType::Bool, sqlExpression: 'o.active'),
				new ExportFieldDefinition('created_at', 'Created At', ExportFieldType::Datetime, sqlExpression: 'o.created_at'),
				new ExportFieldDefinition('hidden', 'Hidden', ExportFieldType::String, filterable: false),
			],
		);
	}

	public function testParsesNestedAndOrTreeAndNormalizesDates(): void
	{
		$group = $this->parser->parse([
			'combinator' => 'and',
			'items' => [
				['field' => 'status', 'operator' => 'in', 'value' => 'draft, published'],
				['field' => 'created_at', 'operator' => 'lte', 'value' => '2026-12-19'],
				[
					'combinator' => 'or',
					'items' => [
						['field' => 'title', 'operator' => 'contains', 'value' => 'summit'],
						['field' => 'active', 'operator' => 'eq', 'value' => 'true'],
					],
				],
			],
		], $this->dataset);

		self::assertNotNull($group);
		self::assertSame('and', $group->combinator);
		self::assertCount(3, $group->items);
		self::assertSame(['draft', 'published'], $group->items[0]->value);
		// Canonical UTC day start; compiler & evaluator apply half-open [dayStart, nextDayStart).
		self::assertSame('2026-12-19 00:00:00', $group->items[1]->value);
		self::assertTrue($group->items[1]->dateOnly);
	}

	public function testRejectsExcessiveNestingDepth(): void
	{
		$this->expectException(InvalidExportConditionException::class);
		$this->parser->parse([
			'combinator' => 'and',
			'items' => [[
				'combinator' => 'or',
				'items' => [[
					'combinator' => 'and',
					'items' => [[
						'combinator' => 'or',
						'items' => [['field' => 'id', 'operator' => 'eq', 'value' => 1]],
					]],
				]],
			]],
		], $this->dataset);
	}

	public function testRejectsDisallowedOperatorForType(): void
	{
		$this->expectException(InvalidExportConditionException::class);
		$this->parser->parse([
			'combinator' => 'and',
			'items' => [['field' => 'active', 'operator' => 'contains', 'value' => 'tr']],
		], $this->dataset);
	}

	public function testRejectsUnknownAndNonFilterableFields(): void
	{
		$this->expectException(InvalidExportConditionException::class);
		$this->parser->parse([
			'combinator' => 'and',
			'items' => [['field' => 'hidden', 'operator' => 'eq', 'value' => 'x']],
		], $this->dataset);
	}

	public function testRejectsExcessiveEmptyGroups(): void
	{
		$items = [];
		for ($i = 0; $i <= ConditionTreeParser::MAX_GROUPS; ++$i) {
			$items[] = ['combinator' => 'and', 'items' => []];
		}

		$this->expectException(InvalidExportConditionException::class);
		$this->parser->parse(['combinator' => 'and', 'items' => $items], $this->dataset);
	}
}
