<?php

declare(strict_types=1);

namespace iikiti\CMS\Export;

/**
 * Zero-dependency streaming OOXML (.xlsx) writer using PHP's built-in
 * ZipArchive and XMLWriter. Uses inlineStr cells so memory stays O(1)
 * regardless of row count.
 */
final class XlsxWriter
{
	/**
	 * @param list<string>                               $headers
	 * @param iterable<list<string|int|float|bool|null>> $rows
	 *
	 * @return string Path to a temporary .xlsx file (caller owns cleanup)
	 */
	public function writeTempFile(string $sheetTitle, array $headers, iterable $rows): string
	{
		$safeSheetTitle = SpreadsheetCellSanitizer::sanitizeSheetName($sheetTitle);
		$sheetXmlPath = $this->createTempPath('iikiti_xlsx_sheet_');
		$xlsxPath = $this->createTempPath('iikiti_xlsx_');

		try {
			$this->writeWorksheetXml($sheetXmlPath, $headers, $rows);
			$this->packageArchive($xlsxPath, $sheetXmlPath, $safeSheetTitle);

			return $xlsxPath;
		} catch (\Throwable $e) {
			if (is_file($xlsxPath)) {
				@unlink($xlsxPath);
			}
			throw $e;
		} finally {
			if (is_file($sheetXmlPath)) {
				@unlink($sheetXmlPath);
			}
		}
	}

	/**
	 * @param list<string>                               $headers
	 * @param iterable<list<string|int|float|bool|null>> $rows
	 */
	private function writeWorksheetXml(string $sheetXmlPath, array $headers, iterable $rows): void
	{
		$writer = new \XMLWriter();
		if (!$writer->openUri($sheetXmlPath)) {
			throw new \RuntimeException('Failed to open temporary XML stream for XLSX worksheet.');
		}

		$writer->startDocument('1.0', 'UTF-8', 'yes');
		$writer->startElement('worksheet');
		$writer->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

		// Freeze header row (row 1).
		$writer->startElement('sheetViews');
		$writer->startElement('sheetView');
		$writer->writeAttribute('workbookViewId', '0');
		$writer->startElement('pane');
		$writer->writeAttribute('ySplit', '1');
		$writer->writeAttribute('topLeftCell', 'A2');
		$writer->writeAttribute('activePane', 'bottomLeft');
		$writer->writeAttribute('state', 'frozen');
		$writer->endElement(); // pane
		$writer->endElement(); // sheetView
		$writer->endElement(); // sheetViews

		$writer->startElement('sheetData');

		$rowIndex = 1;
		if ([] !== $headers) {
			$this->writeRow($writer, $rowIndex, $headers, isHeader: true);
			++$rowIndex;
		}

		foreach ($rows as $row) {
			$this->writeRow($writer, $rowIndex, $row, isHeader: false);
			++$rowIndex;
		}

		$writer->endElement(); // sheetData

		if ([] !== $headers) {
			$lastCol = self::columnLetter(count($headers));
			$lastRow = max(1, $rowIndex - 1);
			$writer->startElement('autoFilter');
			$writer->writeAttribute('ref', sprintf('A1:%s%d', $lastCol, $lastRow));
			$writer->endElement();
		}

		$writer->endElement(); // worksheet
		$writer->endDocument();
		$writer->flush();
	}

	/**
	 * @param list<string|int|float|bool|null> $cells
	 */
	private function writeRow(\XMLWriter $writer, int $rowIndex, array $cells, bool $isHeader): void
	{
		$writer->startElement('row');
		$writer->writeAttribute('r', (string) $rowIndex);

		$colIndex = 1;
		foreach ($cells as $value) {
			$cellRef = self::columnLetter($colIndex).$rowIndex;
			$writer->startElement('c');
			$writer->writeAttribute('r', $cellRef);

			if ($isHeader) {
				$writer->writeAttribute('s', '1');
			}

			if (null === $value) {
				// Empty cell.
			} elseif (is_int($value) || (is_float($value) && is_finite($value))) {
				$writer->writeElement('v', (string) $value);
			} elseif (is_bool($value)) {
				$writer->writeAttribute('t', 'b');
				$writer->writeElement('v', $value ? '1' : '0');
			} else {
				// Strip XML-illegal control bytes BEFORE formula neutralization so
				// inputs like "\x00=HYPERLINK(...)" cannot bypass CWE-1236 defense.
				$safeText = SpreadsheetCellSanitizer::neutralize(
					SpreadsheetCellSanitizer::sanitizeXmlString((string) $value),
				);
				$writer->writeAttribute('t', 'inlineStr');
				$writer->startElement('is');
				$writer->startElement('t');
				if (str_starts_with($safeText, ' ') || str_ends_with($safeText, ' ') || str_contains($safeText, "\n") || str_contains($safeText, "\t")) {
					$writer->writeAttribute('xml:space', 'preserve');
				}
				$writer->text($safeText);
				$writer->endElement(); // t
				$writer->endElement(); // is
			}

			$writer->endElement(); // c
			++$colIndex;
		}

		$writer->endElement(); // row
	}

	private function packageArchive(string $xlsxPath, string $sheetXmlPath, string $sheetTitle): void
	{
		$zip = new \ZipArchive();
		$opened = $zip->open($xlsxPath, \ZipArchive::OVERWRITE | \ZipArchive::CREATE);
		if (true !== $opened) {
			throw new \RuntimeException(sprintf('Failed to create XLSX archive (ZipArchive error code %s).', (string) $opened));
		}

		$closed = false;
		try {
			$entries = [
				'[Content_Types].xml' => $this->buildContentTypesXml(),
				'_rels/.rels' => $this->buildRootRelsXml(),
				'xl/workbook.xml' => $this->buildWorkbookXml($sheetTitle),
				'xl/_rels/workbook.xml.rels' => $this->buildWorkbookRelsXml(),
				'xl/styles.xml' => $this->buildStylesXml(),
			];
			foreach ($entries as $name => $content) {
				if (!$zip->addFromString($name, $content)) {
					throw new \RuntimeException(sprintf('Failed to add "%s" to XLSX archive.', $name));
				}
			}
			if (!$zip->addFile($sheetXmlPath, 'xl/worksheets/sheet1.xml')) {
				throw new \RuntimeException('Failed to add worksheet XML to XLSX archive.');
			}

			$closed = $zip->close();
			if (!$closed) {
				throw new \RuntimeException('Failed to finalize XLSX archive.');
			}
		} finally {
			if (!$closed) {
				@$zip->close();
			}
		}
	}

	private function buildContentTypesXml(): string
	{
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
			'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
			'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
			'<Default Extension="xml" ContentType="application/xml"/>'.
			'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.
			'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'.
			'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.
			'</Types>';
	}

	private function buildRootRelsXml(): string
	{
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
			'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'.
			'</Relationships>';
	}

	private function buildWorkbookXml(string $sheetTitle): string
	{
		$escapedTitle = htmlspecialchars($sheetTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8');

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
			'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '.
			'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.
			'<sheets>'.
			'<sheet name="'.$escapedTitle.'" sheetId="1" r:id="rId1"/>'.
			'</sheets>'.
			'</workbook>';
	}

	private function buildWorkbookRelsXml(): string
	{
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
			'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'.
			'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'.
			'</Relationships>';
	}

	private function buildStylesXml(): string
	{
		// Style index 0: default regular font. Style index 1: bold header font.
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
			'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.
			'<fonts count="2">'.
			'<font><sz val="11"/><name val="Calibri"/></font>'.
			'<font><b/><sz val="11"/><name val="Calibri"/></font>'.
			'</fonts>'.
			'<fills count="2">'.
			'<fill><patternFill patternType="none"/></fill>'.
			'<fill><patternFill patternType="gray125"/></fill>'.
			'</fills>'.
			'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'.
			'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'.
			'<cellXfs count="2">'.
			'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'.
			'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'.
			'</cellXfs>'.
			'</styleSheet>';
	}

	private function createTempPath(string $prefix): string
	{
		$path = tempnam(sys_get_temp_dir(), $prefix);
		if (false === $path) {
			throw new \RuntimeException('Unable to create temporary file for XLSX export.');
		}

		return $path;
	}

	/**
	 * Converts a 1-based column index to an Excel column letter (1 => A, 27 => AA).
	 */
	public static function columnLetter(int $index): string
	{
		$letter = '';
		$num = max(1, $index);
		while ($num > 0) {
			--$num;
			$letter = chr(65 + ($num % 26)).$letter;
			$num = intdiv($num, 26);
		}

		return $letter;
	}
}
