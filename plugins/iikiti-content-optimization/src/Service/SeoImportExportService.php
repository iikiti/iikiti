<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

/**
 * Exports and imports object SEO data in CSV (with formula-injection
 * neutralization) and JSON formats, validating every row through
 * {@see PageSeoSettingsNormalizer}.
 */
final readonly class SeoImportExportService
{
	/** @var list<string> */
	public const CSV_COLUMNS = [
		'object_type',
		'object_id',
		'path',
		'locale',
		'title',
		'description',
		'canonical_url',
		'robots_index',
		'robots_follow',
		'robots_noarchive',
		'robots_noimageindex',
		'robots_nosnippet',
		'og_title',
		'og_description',
		'og_type',
		'og_image',
		'twitter_card',
		'twitter_title',
		'twitter_description',
		'twitter_image',
		'twitter_creator',
		'focus_keyword',
		'secondary_keywords',
		'breadcrumb_title',
		'llms_exclude',
		'schema_type',
		'schema_data_json',
	];

	private const COLUMN_TO_SETTING = [
		'title' => 'iikiti_content_optimization_title',
		'description' => 'iikiti_content_optimization_description',
		'canonical_url' => 'iikiti_content_optimization_canonical_url',
		'robots_index' => 'iikiti_content_optimization_robots_index',
		'robots_follow' => 'iikiti_content_optimization_robots_follow',
		'robots_noarchive' => 'iikiti_content_optimization_robots_noarchive',
		'robots_noimageindex' => 'iikiti_content_optimization_robots_noimageindex',
		'robots_nosnippet' => 'iikiti_content_optimization_robots_nosnippet',
		'og_title' => 'iikiti_content_optimization_og_title',
		'og_description' => 'iikiti_content_optimization_og_description',
		'og_type' => 'iikiti_content_optimization_og_type',
		'og_image' => 'iikiti_content_optimization_og_image',
		'twitter_card' => 'iikiti_content_optimization_twitter_card',
		'twitter_title' => 'iikiti_content_optimization_twitter_title',
		'twitter_description' => 'iikiti_content_optimization_twitter_description',
		'twitter_image' => 'iikiti_content_optimization_twitter_image',
		'twitter_creator' => 'iikiti_content_optimization_twitter_creator',
		'focus_keyword' => 'iikiti_content_optimization_focus_keyword',
		'secondary_keywords' => 'iikiti_content_optimization_secondary_keywords',
		'breadcrumb_title' => 'iikiti_content_optimization_breadcrumb_title',
		'llms_exclude' => 'iikiti_content_optimization_llms_exclude',
		'schema_type' => 'iikiti_content_optimization_schema_type',
	];

	public function __construct(
		private PageSeoSettingsNormalizer $normalizer,
	) {
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	public function exportCsv(array $rows): string
	{
		$fp = fopen('php://temp', 'r+');
		if (false === $fp) {
			throw new \RuntimeException('Unable to open temporary CSV stream.');
		}

		fputcsv($fp, self::CSV_COLUMNS, ',', '"', '');
		foreach ($rows as $row) {
			$line = [];
			foreach (self::CSV_COLUMNS as $col) {
				$raw = $row[$col] ?? '';
				$str = is_scalar($raw) ? (string) $raw : (is_array($raw) ? (string) json_encode($raw) : '');
				$line[] = $this->neutralizeFormula($str);
			}
			fputcsv($fp, $line, ',', '"', '');
		}

		rewind($fp);
		$csv = stream_get_contents($fp);
		fclose($fp);

		return false !== $csv ? $csv : '';
	}

	/**
	 * @return array{
	 *     rows: list<array{objectType:string,objectId:int,locale:string,settings:array<string,mixed>}>,
	 *     errors: list<string>
	 * }
	 */
	public function parseCsv(string $csv, int $maxRows = 10_000): array
	{
		if (1 !== preg_match('//u', $csv)) {
			return ['rows' => [], 'errors' => ['CSV payload must be valid UTF-8.']];
		}

		$fp = fopen('php://temp', 'r+');
		if (false === $fp) {
			return ['rows' => [], 'errors' => ['Unable to open CSV parser stream.']];
		}
		fwrite($fp, $csv);
		rewind($fp);

		$headers = fgetcsv($fp, 0, ',', '"', '');
		if (!is_array($headers)) {
			fclose($fp);

			return ['rows' => [], 'errors' => ['CSV header row is missing.']];
		}
		$headers = array_map(static fn (?string $h): string => strtolower(trim((string) $h)), $headers);

		$parsed = [];
		$errors = [];
		$rowNum = 1;
		while (false !== ($data = fgetcsv($fp, 0, ',', '"', ''))) {
			++$rowNum;
			if (count($parsed) >= $maxRows) {
				$errors[] = sprintf('CSV exceeds maximum of %d rows.', $maxRows);
				break;
			}
			$assoc = [];
			foreach ($headers as $idx => $col) {
				$assoc[$col] = isset($data[$idx]) ? $this->stripNeutralizedQuote($data[$idx]) : '';
			}

			$objectType = trim($assoc['object_type'] ?? '');
			$objectId = is_numeric($assoc['object_id'] ?? null) ? (int) $assoc['object_id'] : 0;
			if ('' === $objectType || $objectId < 1) {
				$errors[] = sprintf('Row %d: valid object_type and positive object_id are required.', $rowNum);
				continue;
			}

			$rawSettings = [];
			foreach (self::COLUMN_TO_SETTING as $col => $settingKey) {
				if (array_key_exists($col, $assoc) && '' !== $assoc[$col]) {
					$rawSettings[$settingKey] = $assoc[$col];
				}
			}
			if ('' !== trim($assoc['schema_data_json'] ?? '')) {
				$decoded = json_decode($assoc['schema_data_json'], true);
				if (!is_array($decoded)) {
					$errors[] = sprintf('Row %d: schema_data_json is not valid JSON.', $rowNum);
					continue;
				}
				$rawSettings['iikiti_content_optimization_schema_data'] = $decoded;
			}

			try {
				$normalized = $this->normalizer->normalize($rawSettings);
			} catch (\InvalidArgumentException $e) {
				$errors[] = sprintf('Row %d: %s', $rowNum, $e->getMessage());
				continue;
			}

			$parsed[] = [
				'objectType' => $objectType,
				'objectId' => $objectId,
				'locale' => trim($assoc['locale'] ?? ''),
				'settings' => $normalized,
			];
		}

		fclose($fp);

		return ['rows' => $parsed, 'errors' => $errors];
	}

	private function neutralizeFormula(string $value): string
	{
		$trimmed = ltrim($value, " \t\n\r\0\x0B");
		if ('' !== $trimmed && in_array($trimmed[0], ['=', '+', '-', '@', '|'], true)) {
			return "'".$value;
		}
		if ('' !== $value && in_array($value[0], ["\t", "\r", "\n"], true)) {
			return "'".$value;
		}

		return $value;
	}

	private function stripNeutralizedQuote(string $value): string
	{
		if (strlen($value) >= 2 && "'" === $value[0] && in_array($value[1], ['=', '+', '-', '@', "\t", "\r"], true)) {
			return substr($value, 1);
		}

		return $value;
	}
}
