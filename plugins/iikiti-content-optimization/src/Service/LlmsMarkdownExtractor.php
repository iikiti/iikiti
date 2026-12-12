<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

/**
 * Pure, stateless Markdown extraction and sanitization helper for `/llms.txt`
 * and `/llms-full.txt`.
 */
final class LlmsMarkdownExtractor
{
	public const DEFAULT_MAX_ENTRY_BYTES = 16_384;

	/** @var list<string> */
	private const BLOCK_TEXT_KEYS = ['text', 'content', 'heading', 'title', 'subtitle', 'label', 'caption', 'description', 'summary'];

	/**
	 * Unwrap plain strings, numeric scalars, or `LocalizedValue` JSON shapes
	 * (`{"_localized": true, "translations": {...}}` / segments) using the
	 * preferred locale with fallback to the first non-empty translation.
	 */
	public function unwrapLocalizedValue(mixed $value, ?string $preferredLocale = null): string
	{
		if (is_string($value)) {
			return trim($value);
		}
		if (is_int($value) || is_float($value)) {
			return (string) $value;
		}
		if (!is_array($value)) {
			return '';
		}

		if (isset($value['translations']) && is_array($value['translations'])) {
			$translations = $value['translations'];
			if (null !== $preferredLocale && '' !== $preferredLocale) {
				foreach ($this->localeCandidates($preferredLocale) as $candidate) {
					if (isset($translations[$candidate])) {
						$resolved = $this->unwrapLocalizedValue($translations[$candidate], $preferredLocale);
						if ('' !== $resolved) {
							return $resolved;
						}
					}
				}
			}
			foreach ($translations as $translated) {
				$resolved = $this->unwrapLocalizedValue($translated, $preferredLocale);
				if ('' !== $resolved) {
					return $resolved;
				}
			}

			return '';
		}

		if (isset($value['segments']) && is_array($value['segments'])) {
			$parts = [];
			foreach ($value['segments'] as $segment) {
				if (is_array($segment) && is_string($segment['text'] ?? null)) {
					$parts[] = $segment['text'];
				}
			}

			return trim(implode('', $parts));
		}

		return '';
	}

	/**
	 * Escape inline text for safe Markdown `[Title](URL): Description` lines.
	 */
	public function escapeInline(string $text): string
	{
		if (1 !== preg_match('//u', $text)) {
			return '';
		}
		$clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
		$clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? '';
		if ('' === $clean) {
			return '';
		}

		return str_replace(['\\', '[', ']', '(', ')', '#'], ['\\\\', '\\[', '\\]', '\\(', '\\)', '\\#'], $clean);
	}

	/**
	 * Extract clean Markdown from published `dynamic_blocks` (or localized
	 * `dynamic_blocks_locales` fallback), capped at `$maxBytes`.
	 */
	public function extractFromBlocks(
		mixed $blocks,
		mixed $localizedBlocks = null,
		?string $preferredLocale = null,
		int $maxBytes = self::DEFAULT_MAX_ENTRY_BYTES,
	): string {
		$source = $blocks;
		if ((!is_array($source) || [] === $source) && is_array($localizedBlocks) && [] !== $localizedBlocks) {
			$source = $this->pickLocalizedBlocks($localizedBlocks, $preferredLocale);
		}
		if (!is_array($source) || [] === $source) {
			return '';
		}

		$parts = [];
		$this->collectBlockTree($parts, $source, $preferredLocale);

		return $this->joinAndTruncate($parts, $maxBytes);
	}

	/**
	 * Extract clean Markdown from allowlisted public `CustomContentEntry` properties.
	 *
	 * @param array<string, mixed>  $properties
	 * @param array<string, string> $allowedFieldLabels Map of field property name => human label
	 */
	public function extractFromEntryProperties(
		array $properties,
		array $allowedFieldLabels,
		?string $preferredLocale = null,
		int $maxBytes = self::DEFAULT_MAX_ENTRY_BYTES,
	): string {
		$parts = [];
		foreach ($allowedFieldLabels as $propName => $label) {
			if (!array_key_exists($propName, $properties)) {
				continue;
			}
			$text = $this->stripAndNormalize($this->unwrapLocalizedValue($properties[$propName], $preferredLocale));
			if ('' === $text) {
				continue;
			}
			$parts[] = sprintf('**%s:** %s', $this->escapeInline($label), $text);
		}

		return $this->joinAndTruncate($parts, $maxBytes);
	}

	/**
	 * @param array<mixed> $localizedBlocks
	 */
	private function pickLocalizedBlocks(array $localizedBlocks, ?string $preferredLocale): mixed
	{
		if (null !== $preferredLocale && '' !== $preferredLocale) {
			foreach ($this->localeCandidates($preferredLocale) as $candidate) {
				if (isset($localizedBlocks[$candidate]) && is_array($localizedBlocks[$candidate])) {
					return $localizedBlocks[$candidate];
				}
			}
		}
		foreach ($localizedBlocks as $candidateBlocks) {
			if (is_array($candidateBlocks) && [] !== $candidateBlocks) {
				return $candidateBlocks;
			}
		}

		return null;
	}

	/**
	 * @param list<string> $parts
	 */
	private function collectBlockTree(array &$parts, mixed $node, ?string $preferredLocale, int $depth = 0): void
	{
		if ($depth > 20 || !is_array($node)) {
			return;
		}

		$blockType = is_string($node['type'] ?? null) ? strtolower(trim($node['type'])) : '';
		$props = is_array($node['props'] ?? null) ? $node['props'] : (is_array($node['attributes'] ?? null) ? $node['attributes'] : null);

		if ('' !== $blockType && null !== $props) {
			if (in_array($blockType, ['heading', 'core/heading'], true)) {
				$headingText = $this->stripAndNormalize($this->unwrapLocalizedValue($props['text'] ?? $props['content'] ?? '', $preferredLocale));
				if ('' !== $headingText) {
					$level = is_numeric($props['level'] ?? null) ? max(3, min(6, (int) $props['level'] + 1)) : 3;
					$parts[] = str_repeat('#', $level).' '.$headingText;
				}
			} elseif (in_array($blockType, ['quote', 'blockquote', 'core/quote'], true)) {
				$quoteText = $this->stripAndNormalize($this->unwrapLocalizedValue($props['text'] ?? $props['content'] ?? '', $preferredLocale));
				if ('' !== $quoteText) {
					$parts[] = '> '.str_replace("\n", "\n> ", $quoteText);
				}
			} else {
				foreach (self::BLOCK_TEXT_KEYS as $textKey) {
					if (!array_key_exists($textKey, $props)) {
						continue;
					}
					$text = $this->stripAndNormalize($this->unwrapLocalizedValue($props[$textKey], $preferredLocale));
					if ('' !== $text) {
						$parts[] = $text;
					}
				}
			}
		}

		foreach ($node as $key => $value) {
			if (is_int($key) || in_array($key, ['blocks', 'children', 'items', 'regions', 'main'], true)) {
				$this->collectBlockTree($parts, $value, $preferredLocale, $depth + 1);
			}
		}
	}

	private function stripAndNormalize(string $raw): string
	{
		if ('' === $raw || 1 !== preg_match('//u', $raw)) {
			return '';
		}
		// Decode HTML entities before stripping script/style bodies and HTML tags so entity-encoded markup cannot survive.
		$decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$withoutScripts = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $decoded) ?? $decoded;
		$plain = strip_tags($withoutScripts);
		$plain = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $plain) ?? '';
		$plain = preg_replace('/[ \t]+/u', ' ', $plain) ?? '';
		$plain = preg_replace('/\R{3,}/u', "\n\n", $plain) ?? '';

		return trim($plain);
	}

	/**
	 * @param list<string> $parts
	 */
	private function joinAndTruncate(array $parts, int $maxBytes): string
	{
		$filtered = array_values(array_filter($parts, static fn (string $p): bool => '' !== trim($p)));
		if ([] === $filtered) {
			return '';
		}
		$joined = implode("\n\n", $filtered);
		if (strlen($joined) <= $maxBytes) {
			return $joined;
		}
		$ellipsis = '…';
		$budget = max(0, $maxBytes - strlen($ellipsis));
		$truncated = mb_strcut($joined, 0, $budget, 'UTF-8');

		return rtrim($truncated).$ellipsis;
	}

	/** @return list<string> */
	private function localeCandidates(string $locale): array
	{
		$normalized = str_replace('_', '-', trim($locale));
		$candidates = [$normalized, str_replace('-', '_', $normalized)];
		if (str_contains($normalized, '-')) {
			$candidates[] = explode('-', $normalized, 2)[0];
		}

		return array_values(array_unique(array_filter($candidates, static fn (string $c): bool => '' !== $c)));
	}
}
