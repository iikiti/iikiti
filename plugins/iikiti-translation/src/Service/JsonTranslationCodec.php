<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

/**
 * Versioned JSON envelope encoder/decoder for external agency translation exchange.
 * Enforces byte size, item count, unit count, and strict integer object ID validation.
 */
final readonly class JsonTranslationCodec
{
	public const SCHEMA_VERSION = 1;
	public const MAX_BYTES = 10485760;
	public const MAX_ITEMS = 1000;
	public const MAX_UNITS = 10000;

	/**
	 * @param list<array{
	 *     objectType: string,
	 *     objectId: int,
	 *     sourceHash: string,
	 *     units: list<array{unitId: string, sourceText: string, targetText: ?string, isHtml: bool}>,
	 * }> $items
	 */
	public function encode(string $sourceLocale, string $targetLocale, array $items): string
	{
		return json_encode([
			'schemaVersion' => self::SCHEMA_VERSION,
			'sourceLocale' => $sourceLocale,
			'targetLocale' => $targetLocale,
			'exportedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
			'items' => $items,
		], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return array{
	 *     sourceLocale: string,
	 *     targetLocale: string,
	 *     items: list<array{
	 *         objectType: string,
	 *         objectId: int,
	 *         sourceHash: string,
	 *         units: list<array{unitId: string, sourceText: string, targetText: string}>,
	 *     }>,
	 * }
	 */
	public function decode(string $json): array
	{
		if (strlen($json) > self::MAX_BYTES) {
			throw new \InvalidArgumentException(sprintf('JSON translation payload exceeds %d bytes.', self::MAX_BYTES));
		}

		$data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($data) || self::SCHEMA_VERSION !== ($data['schemaVersion'] ?? null)) {
			throw new \InvalidArgumentException('Unsupported JSON translation schema version.');
		}

		$sourceLocale = is_string($data['sourceLocale'] ?? null) ? trim($data['sourceLocale']) : '';
		$targetLocale = is_string($data['targetLocale'] ?? null) ? trim($data['targetLocale']) : '';
		if ('' === $sourceLocale || '' === $targetLocale) {
			throw new \InvalidArgumentException('JSON translation envelope must include sourceLocale and targetLocale.');
		}

		$items = [];
		$rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
		if (count($rawItems) > self::MAX_ITEMS) {
			throw new \InvalidArgumentException(sprintf('JSON translation payload exceeds maximum item count of %d.', self::MAX_ITEMS));
		}

		$totalUnits = 0;
		foreach ($rawItems as $row) {
			if (!is_array($row)) {
				continue;
			}
			$objectType = is_string($row['objectType'] ?? null) ? trim($row['objectType']) : '';
			$rawId = $row['objectId'] ?? null;
			$objectId = is_int($rawId) ? $rawId : (is_string($rawId) && ctype_digit($rawId) ? (int) $rawId : 0);
			if ('' === $objectType || $objectId <= 0) {
				continue;
			}
			$units = [];
			foreach (is_array($row['units'] ?? null) ? $row['units'] : [] as $u) {
				if (!is_array($u)) {
					continue;
				}
				++$totalUnits;
				if ($totalUnits > self::MAX_UNITS) {
					throw new \InvalidArgumentException(sprintf('JSON translation payload exceeds maximum unit count of %d.', self::MAX_UNITS));
				}
				$unitId = is_string($u['unitId'] ?? null) ? $u['unitId'] : '';
				$targetText = is_string($u['targetText'] ?? null) ? $u['targetText'] : '';
				if ('' === $unitId || '' === trim($targetText)) {
					continue;
				}
				$units[] = [
					'unitId' => $unitId,
					'sourceText' => is_string($u['sourceText'] ?? null) ? $u['sourceText'] : '',
					'targetText' => $targetText,
				];
			}
			$items[] = [
				'objectType' => $objectType,
				'objectId' => $objectId,
				'sourceHash' => is_string($row['sourceHash'] ?? null) ? $row['sourceHash'] : '',
				'units' => $units,
			];
		}

		return [
			'sourceLocale' => $sourceLocale,
			'targetLocale' => $targetLocale,
			'items' => $items,
		];
	}
}
