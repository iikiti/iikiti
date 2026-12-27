<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

/**
 * Standards-compliant XLIFF 2.1 encoder/decoder with strict XXE and DoS hardening.
 * Rejects non-UTF-8 input, BOM-ambiguous encodings, `XMLReader::DOC_TYPE`, and
 * `XMLReader::ENTITY_REF` node types. Enforces bounded payload and unit limits.
 */
final readonly class XliffCodec
{
	public const NAMESPACE_URI = 'urn:oasis:names:tc:xliff:document:2.1';
	public const MAX_BYTES = 10485760; // 10 MB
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
		$writer = new \XMLWriter();
		$writer->openMemory();
		$writer->startDocument('1.0', 'UTF-8');
		$writer->setIndent(true);
		$writer->startElement('xliff');
		$writer->writeAttribute('xmlns', self::NAMESPACE_URI);
		$writer->writeAttribute('version', '2.1');
		$writer->writeAttribute('srcLang', $sourceLocale);
		$writer->writeAttribute('trgLang', $targetLocale);

		foreach ($items as $item) {
			$writer->startElement('file');
			$writer->writeAttribute('id', $item['objectType'].':'.$item['objectId']);
			$writer->writeAttribute('original', $item['sourceHash']);

			foreach ($item['units'] as $unit) {
				$writer->startElement('unit');
				$writer->writeAttribute('id', $unit['unitId']);
				$writer->writeAttribute('name', $unit['isHtml'] ? 'html' : 'text');
				$writer->startElement('segment');
				$writer->writeElement('source', $unit['sourceText']);
				if (null !== $unit['targetText']) {
					$writer->writeElement('target', $unit['targetText']);
				}
				$writer->endElement(); // segment
				$writer->endElement(); // unit
			}

			$writer->endElement(); // file
		}

		$writer->endElement(); // xliff
		$writer->endDocument();

		return $writer->outputMemory();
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
	public function decode(string $xml): array
	{
		if (strlen($xml) > self::MAX_BYTES) {
			throw new \InvalidArgumentException(sprintf('XLIFF payload exceeds maximum allowed size of %d bytes.', self::MAX_BYTES));
		}

		// Strip UTF-8 BOM if present; reject UTF-16/UTF-32 BOMs so encoding cannot bypass node checks.
		if (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF") || str_starts_with($xml, "\x00\x00\xFE\xFF") || str_starts_with($xml, "\xFF\xFE\x00\x00")) {
			throw new \InvalidArgumentException('Unsupported XLIFF BOM encoding. Only UTF-8 is accepted.');
		}
		if (str_starts_with($xml, "\xEF\xBB\xBF")) {
			$xml = substr($xml, 3);
		}
		if (!mb_check_encoding($xml, 'UTF-8')) {
			throw new \InvalidArgumentException('XLIFF payload must be valid UTF-8.');
		}

		$prevErrors = libxml_use_internal_errors(true);
		$reader = \XMLReader::fromString($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT);
		try {
			$sourceLocale = '';
			$targetLocale = '';
			$items = [];
			$currentFile = null;
			$currentUnitId = null;
			$currentSource = '';
			$currentTarget = null;
			$inSource = false;
			$inTarget = false;
			$totalUnits = 0;

			while ($reader->read()) {
				$nodeType = $reader->nodeType;
				if (\XMLReader::DOC_TYPE === $nodeType || \XMLReader::ENTITY_REF === $nodeType || \XMLReader::ENTITY === $nodeType) {
					throw new \InvalidArgumentException('XLIFF DTD and entity declarations are strictly forbidden.');
				}

				if (\XMLReader::ELEMENT === $nodeType) {
					$local = $reader->localName;
					if ('xliff' === $local) {
						$sourceLocale = $reader->getAttribute('srcLang') ?? '';
						$targetLocale = $reader->getAttribute('trgLang') ?? '';
					} elseif ('file' === $local) {
						$fileId = $reader->getAttribute('id') ?? '';
						$parts = explode(':', $fileId, 2);
						if (2 !== count($parts) || !ctype_digit($parts[1])) {
							throw new \InvalidArgumentException(sprintf('Invalid XLIFF <file id="%s">. Expected "{type}:{id}".', $fileId));
						}
						$currentFile = [
							'objectType' => $parts[0],
							'objectId' => (int) $parts[1],
							'sourceHash' => $reader->getAttribute('original') ?? '',
							'units' => [],
						];
					} elseif ('unit' === $local && null !== $currentFile) {
						++$totalUnits;
						if ($totalUnits > self::MAX_UNITS) {
							throw new \InvalidArgumentException(sprintf('XLIFF exceeds maximum unit count of %d.', self::MAX_UNITS));
						}
						$currentUnitId = $reader->getAttribute('id') ?? '';
						$currentSource = '';
						$currentTarget = null;
					} elseif ('source' === $local && null !== $currentUnitId) {
						$inSource = !$reader->isEmptyElement;
					} elseif ('target' === $local && null !== $currentUnitId) {
						$currentTarget = '';
						$inTarget = !$reader->isEmptyElement;
					}
				} elseif (\XMLReader::TEXT === $nodeType || \XMLReader::CDATA === $nodeType || \XMLReader::SIGNIFICANT_WHITESPACE === $nodeType) {
					if ($inSource) {
						$currentSource .= $reader->value;
					} elseif ($inTarget) {
						$currentTarget = ($currentTarget ?? '').$reader->value;
					}
				} elseif (\XMLReader::END_ELEMENT === $nodeType) {
					$local = $reader->localName;
					if ('source' === $local) {
						$inSource = false;
					} elseif ('target' === $local) {
						$inTarget = false;
					} elseif ('unit' === $local && null !== $currentFile && null !== $currentUnitId) {
						if ('' !== $currentUnitId && null !== $currentTarget && '' !== trim($currentTarget)) {
							$currentFile['units'][] = [
								'unitId' => $currentUnitId,
								'sourceText' => $currentSource,
								'targetText' => $currentTarget,
							];
						}
						$currentUnitId = null;
					} elseif ('file' === $local && null !== $currentFile) {
						$items[] = $currentFile;
						$currentFile = null;
					}
				}
			}

			if (false !== libxml_get_last_error()) {
				throw new \InvalidArgumentException('Malformed XLIFF XML.');
			}

			if ('' === $sourceLocale || '' === $targetLocale) {
				throw new \InvalidArgumentException('XLIFF root element must include srcLang and trgLang attributes.');
			}

			return [
				'sourceLocale' => $sourceLocale,
				'targetLocale' => $targetLocale,
				'items' => $items,
			];
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($prevErrors);
		}
	}
}
