<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Export;

use iikiti\CMS\Export\TabularExporter;
use iikiti\CMS\Export\TabularExportFormat;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TabularExporterTest extends TestCase
{
	public function testCsvStreamOutputAndFormulaNeutralization(): void
	{
		$exporter = new TabularExporter();
		$response = $exporter->createDownloadResponse(
			format: TabularExportFormat::Csv,
			filenameBase: 'events:export',
			sheetTitle: 'Events',
			headers: ['ID', 'Title', 'Published', 'Amount'],
			rows: [
				[1, '=EVIL()', true, 42.5],
				[2, 'Hello, "World"', false, null],
			],
		);

		self::assertInstanceOf(StreamedResponse::class, $response);
		self::assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
		self::assertSame('attachment; filename="events-export.csv"', $response->headers->get('Content-Disposition'));
		self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

		ob_start();
		$response->sendContent();
		$csv = (string) ob_get_clean();

		self::assertStringNotContainsString("\xEF\xBB\xBF", $csv);
		$lines = preg_split('/\r?\n/', trim($csv));
		self::assertIsArray($lines);
		self::assertSame('ID,Title,Published,Amount', $lines[0]);
		self::assertSame("1,'=EVIL(),true,42.5", $lines[1]);
		self::assertSame('2,"Hello, ""World""",false,', $lines[2]);
	}

	public function testXlsxCreatesValidArchiveWithNeutralizedInlineStringsAndTypes(): void
	{
		$exporter = new TabularExporter();
		$response = $exporter->createDownloadResponse(
			format: TabularExportFormat::Xlsx,
			filenameBase: 'attendees-export',
			sheetTitle: 'Attendees: 2026/Q4',
			headers: ['ID', 'Name', 'Checked In'],
			rows: [
				[10, "=cmd|' /C calc'!A0\x00", true],
				[20, 'Normal Name', false],
			],
		);

		self::assertInstanceOf(BinaryFileResponse::class, $response);
		self::assertSame(
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			$response->headers->get('Content-Type'),
		);
		self::assertSame('attachment; filename="attendees-export.xlsx"', $response->headers->get('Content-Disposition'));

		$path = $response->getFile()->getPathname();
		self::assertFileExists($path);

		$zip = new \ZipArchive();
		self::assertTrue($zip->open($path));

		try {
			$expectedParts = [
				'[Content_Types].xml',
				'_rels/.rels',
				'xl/workbook.xml',
				'xl/_rels/workbook.xml.rels',
				'xl/styles.xml',
				'xl/worksheets/sheet1.xml',
			];
			foreach ($expectedParts as $part) {
				$xml = $zip->getFromName($part);
				self::assertIsString($xml, sprintf('Missing OOXML part %s', $part));
				$dom = new \DOMDocument();
				self::assertTrue($dom->loadXML($xml), sprintf('Invalid XML in %s', $part));
			}

			$sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
			self::assertStringContainsString('state="frozen"', $sheetXml);
			self::assertStringContainsString('<autoFilter ref="A1:C3"/>', $sheetXml);
			self::assertStringContainsString("'=cmd|' /C calc'!A0", $sheetXml);
			self::assertStringContainsString('<v>10</v>', $sheetXml);
			self::assertStringContainsString('t="b"', $sheetXml);
		} finally {
			$zip->close();
			@unlink($path);
		}
	}

	public function testXlsxNeutralizesControlBytePrefixedFormulaAfterXmlSanitization(): void
	{
		$exporter = new TabularExporter();
		$response = $exporter->createDownloadResponse(
			format: TabularExportFormat::Xlsx,
			filenameBase: 'cwe1236',
			sheetTitle: 'Sheet',
			headers: ['Value'],
			rows: [["\x00=HYPERLINK(\"https://attacker.example\")"]],
		);

		self::assertInstanceOf(BinaryFileResponse::class, $response);
		$path = $response->getFile()->getPathname();
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($path));
		try {
			$sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
			self::assertStringContainsString("'=HYPERLINK(", $sheetXml);
			self::assertStringNotContainsString("\x00", $sheetXml);
		} finally {
			$zip->close();
			@unlink($path);
		}
	}

	public function testJsonStreamAutoComputesRowCountForGenerator(): void
	{
		$generator = (static function (): \Generator {
			yield [1, 'first'];
			yield [2, 'second'];
		})();

		$response = new TabularExporter()->createDownloadResponse(
			format: TabularExportFormat::Json,
			filenameBase: 'gen',
			sheetTitle: 'Gen',
			headers: ['ID', 'Name'],
			rows: $generator,
			columnKeys: ['id', 'name'],
			metadata: ['dataset' => 'gen', 'truncated' => true],
		);

		ob_start();
		$response->sendContent();
		$decoded = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(2, $decoded['rowCount']);
		self::assertTrue($decoded['truncated']);
		self::assertSame('first', $decoded['items'][0]['name']);
	}

	public function testColumnLetterAboveZ(): void
	{
		self::assertSame('A', \iikiti\CMS\Export\XlsxWriter::columnLetter(1));
		self::assertSame('Z', \iikiti\CMS\Export\XlsxWriter::columnLetter(26));
		self::assertSame('AA', \iikiti\CMS\Export\XlsxWriter::columnLetter(27));
	}

	public function testJsonStreamPreservesNativeTypesAndSkipsFormulaApostrophe(): void
	{
		$exporter = new TabularExporter();
		$response = $exporter->createDownloadResponse(
			format: TabularExportFormat::Json,
			filenameBase: 'orders-export',
			sheetTitle: 'Orders',
			headers: ['ID', 'Note', 'Paid', 'Total', 'Optional'],
			rows: [
				[1, '=NOT_A_FORMULA', true, 1999, null],
				[2, 'Normal', false, 250.5, 'ok'],
			],
			columnKeys: ['id', 'note', 'paid', 'total', 'optional'],
			metadata: ['dataset' => 'orders', 'rowCount' => 2, 'truncated' => false, 'exportedAt' => '2026-12-19T12:00:00+00:00'],
		);

		self::assertInstanceOf(StreamedResponse::class, $response);
		self::assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
		self::assertSame('attachment; filename="orders-export.json"', $response->headers->get('Content-Disposition'));
		self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

		ob_start();
		$response->sendContent();
		$json = (string) ob_get_clean();

		$decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('orders', $decoded['dataset']);
		self::assertSame(2, $decoded['rowCount']);
		self::assertFalse($decoded['truncated']);
		self::assertSame('2026-12-19T12:00:00+00:00', $decoded['exportedAt']);
		self::assertCount(2, $decoded['items']);
		self::assertSame([
			'id' => 1,
			'note' => '=NOT_A_FORMULA',
			'paid' => true,
			'total' => 1999,
			'optional' => null,
		], $decoded['items'][0]);
		self::assertSame(250.5, $decoded['items'][1]['total']);
	}
}
