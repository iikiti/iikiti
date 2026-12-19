<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Export;

use iikiti\CMS\Export\SpreadsheetCellSanitizer;
use PHPUnit\Framework\TestCase;

final class SpreadsheetCellSanitizerTest extends TestCase
{
	public function testNeutralizePrefixesFormulaTriggers(): void
	{
		self::assertSame("'=SUM(A1:A2)", SpreadsheetCellSanitizer::neutralize('=SUM(A1:A2)'));
		self::assertSame("'+1+1", SpreadsheetCellSanitizer::neutralize('+1+1'));
		self::assertSame("'-2+3", SpreadsheetCellSanitizer::neutralize('-2+3'));
		self::assertSame("'@cmd", SpreadsheetCellSanitizer::neutralize('@cmd'));
		self::assertSame("'|calc", SpreadsheetCellSanitizer::neutralize('|calc'));
		self::assertSame("'  =EVIL()", SpreadsheetCellSanitizer::neutralize('  =EVIL()'));
		self::assertSame("'\tformula", SpreadsheetCellSanitizer::neutralize("\tformula"));
		self::assertSame("'\rformula", SpreadsheetCellSanitizer::neutralize("\rformula"));
		self::assertSame("'\nformula", SpreadsheetCellSanitizer::neutralize("\nformula"));
		self::assertSame("'\x00=HYPERLINK(\"https://evil\")", SpreadsheetCellSanitizer::neutralize("\x00=HYPERLINK(\"https://evil\")"));
		self::assertSame("'\xEF\xBB\xBF=SUM(1,2)", SpreadsheetCellSanitizer::neutralize("\xEF\xBB\xBF=SUM(1,2)"));
	}

	public function testNeutralizeLeavesSafeValuesUnchanged(): void
	{
		self::assertSame('', SpreadsheetCellSanitizer::neutralize(''));
		self::assertSame('Alice Example', SpreadsheetCellSanitizer::neutralize('Alice Example'));
		self::assertSame('alice@example.com', SpreadsheetCellSanitizer::neutralize('alice@example.com'));
		self::assertSame('12345', SpreadsheetCellSanitizer::neutralize('12345'));
	}

	public function testSanitizeXmlStringStripsIllegalControlChars(): void
	{
		$input = "Hello\x00\x01\x08\x0B\x0C\x0E\x1F\tWorld\nLine2";
		self::assertSame("Hello\tWorld\nLine2", SpreadsheetCellSanitizer::sanitizeXmlString($input));
	}

	public function testSanitizeSheetName(): void
	{
		self::assertSame('Sheet1', SpreadsheetCellSanitizer::sanitizeSheetName(''));
		self::assertSame('Sheet1', SpreadsheetCellSanitizer::sanitizeSheetName("''"));
		self::assertSame('Events Attendees 2026', SpreadsheetCellSanitizer::sanitizeSheetName('Events:Attendees/2026*?[]\\'));
		$long = SpreadsheetCellSanitizer::sanitizeSheetName(str_repeat('A', 45));
		self::assertSame(31, mb_strlen($long, 'UTF-8'));
	}

	public function testSanitizeFilenameBase(): void
	{
		self::assertSame('export', SpreadsheetCellSanitizer::sanitizeFilenameBase('...'));
		self::assertSame('custom_content-posts-export', SpreadsheetCellSanitizer::sanitizeFilenameBase('custom_content:posts/export'));
	}
}
