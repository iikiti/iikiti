<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\CustomContent;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use PHPUnit\Framework\TestCase;

final class CustomContentEntryValidatorTest extends TestCase
{
	private CustomContentEntryValidator $validator;

	protected function setUp(): void
	{
		$this->validator = new CustomContentEntryValidator(new RichTextSanitizer());
	}

	public function testNormalizeSchemaIncludesDeprecatedFlagsAndForcesRequiredFalse(): void
	{
		$normalized = $this->validator->validateAndNormalizeSchema([
			[
				'name' => 'subtitle',
				'type' => 'text',
				'required' => true,
				'deprecated' => true,
				'deprecatedInVersion' => 3,
			],
			[
				'name' => 'summary',
				'type' => 'textarea',
				'required' => true,
			],
		]);

		self::assertCount(2, $normalized);
		self::assertTrue($normalized[0]['deprecated']);
		self::assertSame(3, $normalized[0]['deprecatedInVersion']);
		self::assertFalse($normalized[0]['required'], 'Deprecated fields must be forced required=false.');

		self::assertFalse($normalized[1]['deprecated']);
		self::assertNull($normalized[1]['deprecatedInVersion']);
		self::assertTrue($normalized[1]['required']);
	}

	public function testDeprecatedFieldsAreSkippedOnEntryWrite(): void
	{
		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setFieldSchema($this->validator->validateAndNormalizeSchema([
			['name' => 'legacy_code', 'type' => 'text', 'deprecated' => true, 'deprecatedInVersion' => 1],
			['name' => 'headline', 'type' => 'text', 'required' => true],
		]));

		$clean = $this->validator->validateAndSanitizeEntryValues($ct, [
			'legacy_code' => 'SHOULD_BE_IGNORED',
			'headline' => 'Hello',
		]);

		self::assertArrayNotHasKey('legacy_code', $clean);
		self::assertSame('Hello', $clean['headline']);
	}

	public function testValidateFieldValueValidatesScalarAndLocalizedValues(): void
	{
		$numberField = [
			'name' => 'price',
			'type' => 'number',
			'required' => true,
			'min' => 0.0,
			'max' => 100.0,
		];
		self::assertSame(42.5, $this->validator->validateFieldValue($numberField, '42.5', 1));

		$localizedField = [
			'name' => 'tagline',
			'type' => 'text',
			'required' => false,
			'localized' => true,
		];
		self::assertSame(
			['en' => 'Hi', 'fr' => 'Salut'],
			$this->validator->validateFieldValue($localizedField, ['en' => 'Hi', 'fr' => 'Salut'], 1, 'en'),
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->validator->validateFieldValue($numberField, 150, 1);
	}

	public function testValidateAndSanitizeEntryValuesRegression(): void
	{
		$ct = new ContentTypeDefinition();
		$ct->setProperties(new ArrayCollection());
		$ct->setFieldSchema($this->validator->validateAndNormalizeSchema([
			['name' => 'email', 'type' => 'email', 'required' => false],
			['name' => 'count', 'type' => 'number', 'required' => false],
			['name' => 'active', 'type' => 'boolean', 'required' => false],
			['name' => 'tags', 'type' => 'multiselect', 'options' => ['a', 'b']],
		]));

		$clean = $this->validator->validateAndSanitizeEntryValues($ct, [
			'email' => '',
			'count' => '7',
			'active' => 1,
			'tags' => ['a'],
		]);

		self::assertNull($clean['email']);
		self::assertSame(7.0, $clean['count']);
		self::assertTrue($clean['active']);
		self::assertSame(['a'], $clean['tags']);
	}

	public function testAssertReferenceIdsInSitesBatchesPerSiteAndReportsMissing(): void
	{
		$conn = $this->createMock(Connection::class);
		$tableNames = new DatabaseTableNameResolver($conn);

		$conn->expects(self::exactly(2))->
			method('fetchFirstColumn')->
			willReturnOnConsecutiveCalls(
				[10],       // site 1: 10 found, 20 missing
				[30, 40],   // site 2: both found
			);

		$validator = new CustomContentEntryValidator(new RichTextSanitizer(), $conn, $tableNames);
		$failures = $validator->assertReferenceIdsInSites('relation', [
			1 => [10, 20, 10],
			2 => [30, 40],
		]);

		self::assertSame([1 => [20]], $failures);
	}
}
