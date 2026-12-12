<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\SchemaEvolution;

use iikiti\CMS\Content\SchemaEvolution\FieldValueCoercer;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use PHPUnit\Framework\TestCase;

final class FieldValueCoercerTest extends TestCase
{
	private FieldValueCoercer $coercer;

	protected function setUp(): void
	{
		$this->coercer = new FieldValueCoercer(new RichTextSanitizer());
	}

	public function testMinimalAllowListMatrix(): void
	{
		self::assertTrue($this->coercer->isSupported('text', 'textarea'));
		self::assertTrue($this->coercer->isSupported('textarea', 'text'));
		self::assertTrue($this->coercer->isSupported('text', 'richtext'));
		self::assertTrue($this->coercer->isSupported('number', 'text'));
		self::assertTrue($this->coercer->isSupported('text', 'number'));
		self::assertTrue($this->coercer->isSupported('select', 'multiselect'));
		self::assertTrue($this->coercer->isSupported('multiselect', 'select'));
		self::assertTrue($this->coercer->isSupported('date', 'datetime'));
		self::assertTrue($this->coercer->isSupported('datetime', 'date'));
		self::assertTrue($this->coercer->isSupported('relation', 'relation'));
		self::assertTrue($this->coercer->isSupported('text', 'text', false, true));
		self::assertTrue($this->coercer->isSupported('text', 'text', true, false));

		self::assertFalse($this->coercer->isSupported('boolean', 'date'));
		self::assertFalse($this->coercer->isSupported('json', 'number'));
		self::assertFalse($this->coercer->isSupported('text', 'email'));

		self::assertTrue($this->coercer->isLossy('datetime', 'date'));
		self::assertTrue($this->coercer->isLossy('multiselect', 'select'));
		self::assertTrue($this->coercer->isLossy('text', 'text', true, false));
		self::assertFalse($this->coercer->isLossy('date', 'datetime'));
	}

	public function testTextToRichTextEscapesAndSanitizes(): void
	{
		$res = $this->coercer->coerce(['type' => 'text'], ['type' => 'richtext'], '<script>alert(1)</script>Hello');
		self::assertTrue($res['ok']);
		self::assertIsString($res['value']);
		self::assertStringNotContainsString('<script>', $res['value']);
		self::assertStringContainsString('Hello', $res['value']);
	}

	public function testNumberAndTextCoercions(): void
	{
		$ok = $this->coercer->coerce(['type' => 'text'], ['type' => 'number'], ' 42.5 ');
		self::assertTrue($ok['ok']);
		self::assertSame(42.5, $ok['value']);

		$bad = $this->coercer->coerce(['type' => 'text'], ['type' => 'number'], 'not-a-number');
		self::assertFalse($bad['ok']);

		$toStr = $this->coercer->coerce(['type' => 'number'], ['type' => 'text'], 12);
		self::assertTrue($toStr['ok']);
		self::assertSame('12', $toStr['value']);
	}

	public function testSelectMultiselectCoercions(): void
	{
		$wrapped = $this->coercer->coerce(['type' => 'select'], ['type' => 'multiselect'], 'red');
		self::assertTrue($wrapped['ok']);
		self::assertSame(['red'], $wrapped['value']);

		$unwrapped = $this->coercer->coerce(['type' => 'multiselect'], ['type' => 'select'], ['red']);
		self::assertTrue($unwrapped['ok']);
		self::assertSame('red', $unwrapped['value']);

		$multiFail = $this->coercer->coerce(['type' => 'multiselect'], ['type' => 'select'], ['red', 'blue']);
		self::assertFalse($multiFail['ok']);
	}

	public function testDateAndDatetimeCoercions(): void
	{
		$toDt = $this->coercer->coerce(['type' => 'date'], ['type' => 'datetime'], '2026-12-12');
		self::assertTrue($toDt['ok']);
		self::assertSame('2026-12-12T00:00:00Z', $toDt['value']);

		$toDate = $this->coercer->coerce(['type' => 'datetime'], ['type' => 'date'], '2026-12-12T15:30:00Z');
		self::assertTrue($toDate['ok']);
		self::assertSame('2026-12-12', $toDate['value']);
	}

	public function testScalarAndLocalizedCoercionsUseSiteDefaultLocale(): void
	{
		$toLoc = $this->coercer->coerce(
			['type' => 'text', 'localized' => false],
			['type' => 'text', 'localized' => true],
			'Bonjour',
			'fr',
		);
		self::assertTrue($toLoc['ok']);
		self::assertSame(['fr' => 'Bonjour'], $toLoc['value']);

		$toScalar = $this->coercer->coerce(
			['type' => 'text', 'localized' => true],
			['type' => 'text', 'localized' => false],
			['en' => 'Hello', 'fr' => 'Bonjour'],
			'fr',
		);
		self::assertTrue($toScalar['ok']);
		self::assertSame('Bonjour', $toScalar['value']);
	}
}
