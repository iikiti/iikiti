<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\SchemaEvolution;

use iikiti\CMS\Content\SchemaEvolution\FieldChange;
use iikiti\CMS\Content\SchemaEvolution\FieldMigrationOperation;
use iikiti\CMS\Content\SchemaEvolution\FieldValueCoercer;
use iikiti\CMS\Content\SchemaEvolution\SchemaDiffCalculator;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use PHPUnit\Framework\TestCase;

final class SchemaDiffCalculatorTest extends TestCase
{
	private SchemaDiffCalculator $calculator;

	protected function setUp(): void
	{
		$this->calculator = new SchemaDiffCalculator(new FieldValueCoercer(new RichTextSanitizer()));
	}

	public function testRejectsMissingFieldWithoutDeprecateOrDrop(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('without an explicit deprecate/drop or rename');

		$this->calculator->diff(
			[['name' => 'summary', 'type' => 'text']],
			[],
			1,
		);
	}

	public function testRejectsDropIfNotDeprecatedInEarlierVersion(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('must be marked deprecated in an earlier schema version');

		$ops = FieldMigrationOperation::parseList([['type' => 'drop', 'field' => 'summary']]);
		$this->calculator->diff(
			[['name' => 'summary', 'type' => 'text', 'deprecated' => false]],
			[],
			2,
			$ops,
		);
	}

	public function testAllowsDropWhenDeprecatedInEarlierVersion(): void
	{
		$ops = FieldMigrationOperation::parseList([['type' => 'drop', 'field' => 'summary']]);
		$changes = $this->calculator->diff(
			[['name' => 'summary', 'type' => 'text', 'deprecated' => true, 'deprecatedInVersion' => 1]],
			[],
			2,
			$ops,
		);

		self::assertCount(1, $changes);
		self::assertSame('drop', $changes[0]->kind);
		self::assertSame(FieldChange::SEVERITY_BREAKING, $changes[0]->severity);
	}

	public function testRenameRequiresExplicitOpAndBlocksOrphanCollisionWithoutPurge(): void
	{
		$ops = FieldMigrationOperation::parseList([['type' => 'rename', 'from' => 'old_name', 'to' => 'new_name']]);

		try {
			$this->calculator->diff(
				[['name' => 'old_name', 'type' => 'text']],
				[['name' => 'new_name', 'type' => 'text']],
				1,
				$ops,
				['new_name' => 4],
			);
			self::fail('Expected orphan collision exception.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('orphaned property row', $e->getMessage());
		}

		$opsWithPurge = FieldMigrationOperation::parseList([['type' => 'rename', 'from' => 'old_name', 'to' => 'new_name', 'purgeOrphans' => true]]);
		$changes = $this->calculator->diff(
			[['name' => 'old_name', 'type' => 'text']],
			[['name' => 'new_name', 'type' => 'text']],
			1,
			$opsWithPurge,
			['new_name' => 4],
		);
		self::assertSame('rename', $changes[0]->kind);
		self::assertTrue($changes[0]->details['purgeOrphans']);
	}

	public function testTypeChangeRequiresSupportedCoerceOp(): void
	{
		$ops = FieldMigrationOperation::parseList([['type' => 'coerce', 'field' => 'count', 'toType' => 'number', 'onFailure' => 'null']]);
		$changes = $this->calculator->diff(
			[['name' => 'count', 'type' => 'text']],
			[['name' => 'count', 'type' => 'number']],
			1,
			$ops,
		);
		self::assertCount(1, $changes);
		self::assertSame('coerce', $changes[0]->kind);
		self::assertSame(FieldChange::SEVERITY_BREAKING, $changes[0]->severity);
	}

	public function testRejectsUnknownOnFailureMode(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Unsupported onFailure mode');

		FieldMigrationOperation::parseList([['type' => 'coerce', 'field' => 'count', 'toType' => 'number', 'onFailure' => 'invalid_mode']]);
	}

	public function testClassifiesSafeAndDataAffectingChanges(): void
	{
		$changes = $this->calculator->diff(
			[['name' => 'status', 'type' => 'select', 'options' => ['a', 'b'], 'required' => false]],
			[
				['name' => 'status', 'type' => 'select', 'options' => ['a'], 'required' => true],
				['name' => 'notes', 'type' => 'text', 'required' => false],
			],
			1,
		);

		$kinds = array_map(static fn (FieldChange $c): string => $c->kind, $changes);
		self::assertContains('add_optional', $kinds);
		self::assertContains('require_tightened', $kinds);
		self::assertContains('options_removed', $kinds);
	}
}
