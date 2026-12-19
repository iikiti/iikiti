<?php

declare(strict_types=1);

namespace iikiti\CMS\Export;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class TabularExporter
{
	public function __construct(
		private XlsxWriter $xlsxWriter = new XlsxWriter(),
	) {
	}

	/**
	 * @param list<string>                                                                        $headers
	 * @param iterable<list<string|int|float|bool|null>>                                          $rows
	 * @param list<string>|null                                                                   $columnKeys Machine-readable keys for JSON exports (defaults to $headers)
	 * @param array{dataset?: string, rowCount?: int, truncated?: bool, exportedAt?: string}|null $metadata
	 */
	public function createDownloadResponse(
		TabularExportFormat $format,
		string $filenameBase,
		string $sheetTitle,
		array $headers,
		iterable $rows,
		?array $columnKeys = null,
		?array $metadata = null,
	): Response {
		$safeStem = SpreadsheetCellSanitizer::sanitizeFilenameBase($filenameBase);
		$filename = sprintf('%s.%s', $safeStem, $format->fileExtension());

		$commonHeaders = [
			'Content-Type' => $format->contentType(),
			'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
			'Cache-Control' => 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		];

		return match ($format) {
			TabularExportFormat::Csv => $this->createCsvResponse($headers, $rows, $commonHeaders),
			TabularExportFormat::Xlsx => $this->createXlsxResponse($sheetTitle, $headers, $rows, $commonHeaders),
			TabularExportFormat::Json => $this->createJsonResponse($headers, $rows, $columnKeys, $metadata, $commonHeaders),
		};
	}

	/**
	 * @param list<string>                               $headers
	 * @param iterable<list<string|int|float|bool|null>> $rows
	 * @param array<string, string>                      $responseHeaders
	 */
	private function createCsvResponse(array $headers, iterable $rows, array $responseHeaders): StreamedResponse
	{
		return new StreamedResponse(static function () use ($headers, $rows): void {
			$out = fopen('php://output', 'wb');
			if (false === $out) {
				throw new \RuntimeException('Failed to open output stream for CSV export.');
			}

			try {
				if ([] !== $headers) {
					fputcsv($out, array_map(SpreadsheetCellSanitizer::neutralize(...), $headers), ',', '"', '');
				}
				foreach ($rows as $row) {
					$encoded = [];
					foreach ($row as $cell) {
						if (null === $cell) {
							$encoded[] = '';
						} elseif (is_bool($cell)) {
							$encoded[] = $cell ? 'true' : 'false';
						} elseif (is_int($cell) || is_float($cell)) {
							$encoded[] = (string) $cell;
						} else {
							$encoded[] = SpreadsheetCellSanitizer::neutralize($cell);
						}
					}
					fputcsv($out, $encoded, ',', '"', '');
				}
			} finally {
				fclose($out);
			}
		}, 200, $responseHeaders);
	}

	/**
	 * @param list<string>                               $headers
	 * @param iterable<list<string|int|float|bool|null>> $rows
	 * @param array<string, string>                      $responseHeaders
	 */
	private function createXlsxResponse(string $sheetTitle, array $headers, iterable $rows, array $responseHeaders): BinaryFileResponse
	{
		$xlsxPath = $this->xlsxWriter->writeTempFile($sheetTitle, $headers, $rows);
		// Defense-in-depth cleanup if a listener aborts before sendContent().
		register_shutdown_function(static function () use ($xlsxPath): void {
			if (is_file($xlsxPath)) {
				@unlink($xlsxPath);
			}
		});
		$response = new BinaryFileResponse($xlsxPath, 200, $responseHeaders);
		$response->deleteFileAfterSend(true);

		return $response;
	}

	/**
	 * Streams JSON envelope {"exportedAt","dataset","rowCount","truncated","items":[...]}
	 * in O(1) memory, preserving native JSON types and skipping spreadsheet CWE-1236
	 * apostrophe neutralization.
	 *
	 * @param list<string>                                                                        $headers
	 * @param iterable<list<string|int|float|bool|null>>                                          $rows
	 * @param list<string>|null                                                                   $columnKeys
	 * @param array{dataset?: string, rowCount?: int, truncated?: bool, exportedAt?: string}|null $metadata
	 * @param array<string, string>                                                               $responseHeaders
	 */
	private function createJsonResponse(
		array $headers,
		iterable $rows,
		?array $columnKeys,
		?array $metadata,
		array $responseHeaders,
	): StreamedResponse {
		$keys = (null !== $columnKeys && count($columnKeys) === count($headers)) ? $columnKeys : $headers;
		$exportedAt = $metadata['exportedAt'] ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$dataset = $metadata['dataset'] ?? '';
		$truncated = $metadata['truncated'] ?? false;
		$declaredRowCount = $metadata['rowCount'] ?? null;

		if (null === $declaredRowCount) {
			$buffered = [];
			foreach ($rows as $row) {
				$buffered[] = $row;
			}
			$rows = $buffered;
			$declaredRowCount = count($buffered);
		}

		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

		return new StreamedResponse(static function () use ($keys, $rows, $exportedAt, $dataset, $declaredRowCount, $truncated, $flags): void {
			echo '{"exportedAt":', json_encode($exportedAt, $flags),
			',"dataset":', json_encode($dataset, $flags),
			',"rowCount":', json_encode($declaredRowCount, $flags),
			',"truncated":', json_encode($truncated, $flags),
			',"items":[';

			$first = true;
			foreach ($rows as $row) {
				$item = [];
				foreach ($keys as $index => $key) {
					$item[$key] = $row[$index] ?? null;
				}
				if (!$first) {
					echo ',';
				}
				$first = false;
				echo json_encode($item, $flags);
			}

			echo ']}';
		}, 200, $responseHeaders);
	}
}
