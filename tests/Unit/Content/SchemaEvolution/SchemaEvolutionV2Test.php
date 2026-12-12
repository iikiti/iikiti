<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\SchemaEvolution;

use iikiti\CMS\Content\SchemaEvolution\FieldMigrationOperation;
use iikiti\CMS\Content\SchemaEvolution\FieldValueCoercer;
use iikiti\CMS\Content\SchemaEvolution\ImpactTokenSigner;
use iikiti\CMS\Content\SchemaEvolution\SchemaDiffCalculator;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use PHPUnit\Framework\TestCase;

final class SchemaEvolutionV2Test extends TestCase
{
	private FieldValueCoercer $coercer;
	private SchemaDiffCalculator $diff;

	protected function setUp(): void
	{
		$this->coercer = new FieldValueCoercer(new RichTextSanitizer());
		$this->diff = new SchemaDiffCalculator($this->coercer);
	}

	public function testAdditionalCoercionPairsAndValueMap(): void
	{
		self::assertTrue($this->coercer->coerce(['type' => 'text'], ['type' => 'email'], 'a@b.com')['ok']);
		self::assertFalse($this->coercer->coerce(['type' => 'text'], ['type' => 'email'], 'not-email')['ok']);
		self::assertTrue($this->coercer->coerce(['type' => 'text'], ['type' => 'url'], 'https://example.com')['ok']);
		self::assertTrue($this->coercer->coerce(['type' => 'text'], ['type' => 'boolean'], 'yes')['value']);
		self::assertFalse($this->coercer->coerce(['type' => 'number'], ['type' => 'boolean'], 0)['value']);
		self::assertFalse($this->coercer->coerce(['type' => 'number'], ['type' => 'boolean'], 2)['ok']);
		self::assertSame(['k' => 1], $this->coercer->coerce(['type' => 'text'], ['type' => 'json'], '{"k":1}')['value']);
		self::assertTrue($this->coercer->isLossy('json', 'text'));

		// valueMap remapping (including boolean true/false keys)
		$mapped = $this->coercer->coerce(['type' => 'select'], ['type' => 'select'], 'draft_v1', 'en', ['draft_v1' => 'draft']);
		self::assertTrue($mapped['ok']);
		self::assertSame('draft', $mapped['value']);

		$boolMapped = $this->coercer->coerce(['type' => 'boolean'], ['type' => 'text'], false, 'en', ['false' => 'no', 'true' => 'yes']);
		self::assertTrue($boolMapped['ok']);
		self::assertSame('no', $boolMapped['value']);

		// Same-type coerce emits FieldChange(kind: 'coerce')
		$sameTypeOps = FieldMigrationOperation::parseList([['type' => 'coerce', 'field' => 'status', 'toType' => 'select', 'valueMap' => ['a' => 'b']]]);
		$changes = $this->diff->diff(
			[['name' => 'status', 'type' => 'select', 'options' => ['a', 'b']]],
			[['name' => 'status', 'type' => 'select', 'options' => ['b']]],
			1,
			$sameTypeOps,
		);
		$kinds = array_map(static fn ($c): string => $c->kind, $changes);
		self::assertContains('coerce', $kinds);
	}

	public function testDeprecationGracePeriodEnforcedAndBypassable(): void
	{
		$now = new \DateTimeImmutable('2026-12-12T12:00:00Z');
		$recentDep = [['name' => 'old', 'type' => 'text', 'deprecated' => true, 'deprecatedInVersion' => 1, 'deprecatedAt' => '2026-12-10T12:00:00Z']];
		$oldDep = [['name' => 'old', 'type' => 'text', 'deprecated' => true, 'deprecatedInVersion' => 1, 'deprecatedAt' => '2026-12-01T12:00:00Z']];
		$dropOp = FieldMigrationOperation::parseList([['type' => 'drop', 'field' => 'old']]);

		// Within 7-day grace period -> rejected
		try {
			$this->diff->diff($recentDep, [], 2, $dropOp, [], 7, $now);
			self::fail('Expected grace period rejection.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('grace period', $e->getMessage());
		}

		// After 7-day grace period -> allowed
		$changes = $this->diff->diff($oldDep, [], 2, $dropOp, [], 7, $now);
		self::assertSame('drop', $changes[0]->kind);

		// Bypass grace period -> allowed
		$bypassOp = FieldMigrationOperation::parseList([['type' => 'drop', 'field' => 'old', 'bypassGracePeriod' => true]]);
		$bypassChanges = $this->diff->diff($recentDep, [], 2, $bypassOp, [], 7, $now);
		self::assertTrue($bypassChanges[0]->details['bypassGracePeriod']);
	}

	public function testOnFailureKeepCollisionAndRequiredGuards(): void
	{
		self::assertSame(str_repeat('a', 56).'__legacy', FieldMigrationOperation::legacyFieldNameFor(str_repeat('a', 62)));

		$ops = FieldMigrationOperation::parseList([['type' => 'coerce', 'field' => 'price', 'toType' => 'number', 'onFailure' => 'keep']]);

		// Reject when required=true and no defaultValue
		try {
			$this->diff->diff(
				[['name' => 'price', 'type' => 'text']],
				[['name' => 'price', 'type' => 'number', 'required' => true]],
				1,
				$ops,
			);
			self::fail('Expected required field guard.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('requires a defaultValue', $e->getMessage());
		}

		// Reject when legacy shadow field already exists
		try {
			$this->diff->diff(
				[['name' => 'price', 'type' => 'text'], ['name' => 'price__legacy', 'type' => 'text']],
				[['name' => 'price', 'type' => 'number']],
				1,
				$ops,
			);
			self::fail('Expected legacy collision rejection.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('already exists', $e->getMessage());
		}
	}

	public function testImpactTokenBindsRewriteReferences(): void
	{
		$signer = new ImpactTokenSigner('test-secret-key-1234567890');
		$schema = [['name' => 'a', 'type' => 'text']];
		$ops = [];
		$now = 1_700_000_000;

		$token = $signer->sign(1, 1, 1, $schema, $ops, 5, $now, 1800, 'draft_only');
		self::assertTrue($signer->verify($token, 1, 1, 1, $schema, $ops, 5, $now + 10, 'draft_only'));
		self::assertFalse($signer->verify($token, 1, 1, 1, $schema, $ops, 5, $now + 10, 'draft_and_published'));
	}
}
