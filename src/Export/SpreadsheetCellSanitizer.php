<?php

declare(strict_types=1);

namespace iikiti\CMS\Export;

final class SpreadsheetCellSanitizer
{
	/**
	 * Neutralizes spreadsheet formula injection (CWE-1236) including leading
	 * whitespace, tabs, newlines, and pipe characters. Consistent with
	 * AuditLogExporter::neutralizeCsvCell().
	 */
	public static function neutralize(string $value): string
	{
		if ('' === $value) {
			return '';
		}

		if (
			1 === preg_match('/^(?:\x{FEFF}|[\x00-\x20\t\r\n])*[=+\-@|]/u', $value) ||
			str_starts_with($value, "\t") ||
			str_starts_with($value, "\r") ||
			str_starts_with($value, "\n")
		) {
			return "'".$value;
		}

		return $value;
	}

	/**
	 * Strips XML 1.0 illegal control characters while preserving tab, LF, and CR.
	 */
	public static function sanitizeXmlString(string $value): string
	{
		if ('' === $value) {
			return '';
		}

		$cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);
		if (null !== $cleaned) {
			return $cleaned;
		}

		// Fallback for malformed UTF-8 sequences: strip raw bytes in illegal range.
		$fallback = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);

		return null !== $fallback ? $fallback : '';
	}

	/**
	 * Sanitizes an Excel worksheet name: strips forbidden characters, trims
	 * leading/trailing apostrophes, and clamps to Excel's 31-character limit.
	 */
	public static function sanitizeSheetName(string $name): string
	{
		$cleaned = self::sanitizeXmlString($name);
		$cleaned = str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $cleaned);
		$cleaned = trim($cleaned);
		$cleaned = trim($cleaned, "'");
		$cleaned = trim((string) preg_replace('/\s+/', ' ', $cleaned));

		if ('' === $cleaned) {
			return 'Sheet1';
		}

		$truncated = mb_substr($cleaned, 0, 31, 'UTF-8');
		$truncated = trim($truncated, "'");

		return '' !== $truncated ? $truncated : 'Sheet1';
	}

	/**
	 * Restricts download filename stems to safe ASCII characters.
	 */
	public static function sanitizeFilenameBase(string $base): string
	{
		$cleaned = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($base));
		$cleaned = trim($cleaned, '.-_');

		return '' !== $cleaned ? $cleaned : 'export';
	}
}
