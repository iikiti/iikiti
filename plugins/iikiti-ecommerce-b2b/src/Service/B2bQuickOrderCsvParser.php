<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

/**
 * Safe, bounded CSV parser for B2B quick-order SKU entry pads.
 * Enforces UTF-8, 512 KB byte cap, 500-row cap, and formula-injection neutralization.
 */
final class B2bQuickOrderCsvParser
{
	public const int MAX_BYTES = 524_288; // 512 KB
	public const int MAX_ROWS = 500;

	/**
	 * @return array{rows: list<array{row: int, sku: string, quantity: int, note: string|null}>, errors: list<array{row: int, message: string}>}
	 */
	public function parse(string $csvContent): array
	{
		if (strlen($csvContent) > self::MAX_BYTES) {
			throw new \InvalidArgumentException('CSV payload exceeds the 512 KB maximum size.');
		}
		if (!mb_check_encoding($csvContent, 'UTF-8')) {
			throw new \InvalidArgumentException('CSV payload must be valid UTF-8.');
		}
		if (str_starts_with($csvContent, "\xEF\xBB\xBF")) {
			$csvContent = substr($csvContent, 3);
		}

		$stream = fopen('php://temp', 'r+');
		if (false === $stream) {
			throw new \RuntimeException('Unable to open temporary stream for CSV parsing.');
		}
		fwrite($stream, $csvContent);
		rewind($stream);

		$rows = [];
		$errors = [];
		$lineNumber = 0;
		$dataRowCount = 0;
		$headerSkipped = false;

		while (($fields = fgetcsv($stream, 0, ',', '"', '')) !== false) {
			++$lineNumber;
			if ([] === $fields || (1 === count($fields) && null === $fields[0])) {
				continue;
			}
			if (1 === count($fields) && '' === trim((string) $fields[0])) {
				continue;
			}

			$col0 = trim((string) ($fields[0] ?? ''));
			if (!$headerSkipped && 'sku' === strtolower($col0)) {
				$headerSkipped = true;
				continue;
			}
			$headerSkipped = true;

			++$dataRowCount;
			if ($dataRowCount > self::MAX_ROWS) {
				$errors[] = ['row' => $lineNumber, 'message' => sprintf('Row limit exceeded (maximum %d rows).', self::MAX_ROWS)];
				break;
			}

			$sku = strtoupper($this->neutralizeCell($col0));
			$rawQty = trim((string) ($fields[1] ?? ''));
			$rawNote = isset($fields[2]) ? trim((string) $fields[2]) : '';

			if ('' === $sku || strlen($sku) > 96) {
				$errors[] = ['row' => $lineNumber, 'message' => 'SKU is missing or exceeds 96 characters.'];
				continue;
			}
			if (1 !== preg_match('/^\d+$/', $rawQty) || (int) $rawQty < 1 || (int) $rawQty > 1_000_000) {
				$errors[] = ['row' => $lineNumber, 'message' => 'Quantity must be a positive integer between 1 and 1,000,000.'];
				continue;
			}

			$note = '' !== $rawNote ? mb_substr($this->neutralizeCell($rawNote), 0, 255, 'UTF-8') : null;
			$rows[] = [
				'row' => $lineNumber,
				'sku' => $sku,
				'quantity' => (int) $rawQty,
				'note' => $note,
			];
		}

		fclose($stream);

		return ['rows' => $rows, 'errors' => $errors];
	}

	/**
	 * Neutralizes spreadsheet formula-injection characters (=, +, -, @, tab, CR),
	 * including when preceded by leading whitespace or ASCII control characters.
	 */
	public function neutralizeCell(string $value): string
	{
		if ('' !== $value && 1 === preg_match('/^[\x00-\x20]*[=+\-@\t\r]/', $value)) {
			return "'".$value;
		}

		return $value;
	}
}
