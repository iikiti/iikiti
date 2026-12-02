<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Service;

use iikiti\CMS\Entity\Object\DigitalAssetTag;
use iikiti\CMS\Value\LocaleTag;

/**
 * Validates and normalizes AI-generated enrichment payloads: enforces WCAG alt
 * text length bounds, valid BCP 47 locale keys, HTML/control-char stripping,
 * and slugified tag lists.
 */
final class EnrichmentResultSanitizer
{
	public const MAX_ALT_CHARS = 150;
	public const MAX_DESCRIPTION_CHARS = 1000;

	/**
	 * @param array<string,mixed> $raw
	 * @param list<string>        $allowedLocales
	 *
	 * @return array{
	 *     alt: array<string,string>,
	 *     description: array<string,string>,
	 *     tags: list<string>,
	 *     decorative: bool,
	 *     ocrText: ?string
	 * }
	 */
	public function sanitize(array $raw, array $allowedLocales, int $maxTags = 8, int $maxOcrBytes = 500000): array
	{
		$allowedMap = [];
		foreach ($allowedLocales as $locale) {
			$allowedMap[(string) LocaleTag::fromString($locale)] = true;
		}

		$alt = $this->sanitizeLocalizedMap($raw['alt'] ?? null, $allowedMap, self::MAX_ALT_CHARS);
		$description = $this->sanitizeLocalizedMap($raw['description'] ?? null, $allowedMap, self::MAX_DESCRIPTION_CHARS);
		$tags = $this->sanitizeTags($raw['tags'] ?? null, $maxTags);
		$decorative = (bool) ($raw['decorative'] ?? false);

		$ocrText = null;
		if (is_string($raw['ocr_text'] ?? null)) {
			$cleaned = $this->cleanText($raw['ocr_text'], preserveNewlines: true);
			if ('' !== $cleaned) {
				$ocrText = mb_strcut($cleaned, 0, max(1, $maxOcrBytes), 'UTF-8');
			}
		}

		return [
			'alt' => $alt,
			'description' => $description,
			'tags' => $tags,
			'decorative' => $decorative,
			'ocrText' => $ocrText,
		];
	}

	/**
	 * @param array<string,bool> $allowedMap
	 *
	 * @return array<string,string>
	 */
	private function sanitizeLocalizedMap(mixed $rawMap, array $allowedMap, int $maxChars): array
	{
		if (!is_array($rawMap)) {
			return [];
		}

		$result = [];
		foreach ($rawMap as $locale => $text) {
			if (!is_string($locale) || !is_string($text)) {
				continue;
			}
			try {
				$tag = LocaleTag::tryFromString($locale);
			} catch (\InvalidArgumentException) {
				continue;
			}
			if (null === $tag) {
				continue;
			}
			$canonical = (string) $tag;
			if ([] !== $allowedMap && !isset($allowedMap[$canonical])) {
				continue;
			}
			$cleaned = $this->cleanText($text, preserveNewlines: false);
			if ('' === $cleaned) {
				continue;
			}
			if (mb_strlen($cleaned, 'UTF-8') > $maxChars) {
				$cleaned = mb_substr($cleaned, 0, $maxChars, 'UTF-8');
			}
			$result[$canonical] = trim($cleaned);
		}

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private function sanitizeTags(mixed $rawTags, int $maxTags): array
	{
		if (!is_array($rawTags)) {
			return [];
		}

		$tags = [];
		foreach ($rawTags as $tag) {
			if (!is_string($tag)) {
				continue;
			}
			$cleaned = $this->cleanText($tag, preserveNewlines: false);
			if ('' === $cleaned) {
				continue;
			}
			try {
				$slug = DigitalAssetTag::slugify($cleaned);
			} catch (\InvalidArgumentException) {
				continue;
			}
			if (!isset($tags[$slug])) {
				$tags[$slug] = mb_strtolower($cleaned, 'UTF-8');
			}
			if (count($tags) >= max(1, $maxTags)) {
				break;
			}
		}

		return array_values($tags);
	}

	public function sanitizePlainText(string $value, int $maxChars): string
	{
		$cleaned = $this->cleanText($value, preserveNewlines: true);
		if (mb_strlen($cleaned, 'UTF-8') > $maxChars) {
			$cleaned = mb_substr($cleaned, 0, $maxChars, 'UTF-8');
		}

		return trim($cleaned);
	}

	private function cleanText(string $value, bool $preserveNewlines): string
	{
		$text = mb_scrub(str_replace("\0", '', $value), 'UTF-8');
		$text = strip_tags($text);
		if ($preserveNewlines) {
			$text = preg_replace('/[^\P{C}\n\t]+/u', '', $text) ?? $text;
		} else {
			$text = preg_replace('/\p{C}+/u', ' ', $text) ?? $text;
			$text = preg_replace('/\s+/u', ' ', $text) ?? $text;
		}

		return trim($text);
	}
}
