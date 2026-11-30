<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;

/**
 * Walks only allow-listed textual content in a {@see RevisionSnapshot}:
 * block `text`/`textarea`/`richtext` fields, `LocalizedValue` maps, and
 * allow-listed settings strings. IDs, CSS, URLs, tags and attributes are
 * never modified.
 */
final readonly class TextValueWalker
{
	private const ALLOWED_FIELD_TYPES = ['text', 'textarea', 'richtext'];
	private const FALLBACK_TEXT_KEYS = ['text', 'content', 'caption', 'alt'];
	private const ALLOWED_SETTINGS_KEYS = [
		'title', 'description', 'metaTitle', 'metaDescription',
		'ogTitle', 'ogDescription', 'headline', 'subtitle',
	];

	public function __construct(
		private BlockTypeRegistry $blockTypes,
		private TextMatcher $matcher,
	) {
	}

	/**
	 * @param list<string>|null $locales
	 *
	 * @return list<array{fieldPath:string, locale:?string, index:int, matched:string, before:string, after:string}>
	 */
	public function scan(
		RevisionSnapshot $snapshot,
		string $search,
		bool $regex,
		bool $caseSensitive,
		bool $wholeWord,
		?array $locales = null,
		?float $deadline = null,
	): array {
		$matches = [];
		$this->walkSnapshot($snapshot, $locales, function (string $path, ?string $locale, string $value, bool $isRichtext) use (&$matches, $search, $regex, $caseSensitive, $wholeWord, $deadline): string {
			$plain = $isRichtext ? $this->extractRichtextPlain($value) : $value;
			foreach ($this->matcher->findMatches($plain, $search, $regex, $caseSensitive, $wholeWord, $deadline) as $m) {
				$matches[] = [
					'fieldPath' => $path,
					'locale' => $locale,
					'index' => $m['index'],
					'matched' => $m['matched'],
					'before' => $m['before'],
					'after' => $m['after'],
				];
			}

			return $value;
		});

		return $matches;
	}

	/**
	 * @param list<string>|null                 $locales
	 * @param array<string,list<int>|true>|null $selectedByPathAndLocale key = "$fieldPath|$locale" -> list of match indices or true for all
	 *
	 * @return array{snapshot:RevisionSnapshot, count:int}
	 */
	public function apply(
		RevisionSnapshot $snapshot,
		string $search,
		string $replacement,
		bool $regex,
		bool $caseSensitive,
		bool $wholeWord,
		?array $locales = null,
		?array $selectedByPathAndLocale = null,
		?float $deadline = null,
	): array {
		$totalCount = 0;
		$updated = $this->walkSnapshot($snapshot, $locales, function (string $path, ?string $locale, string $value, bool $isRichtext) use (&$totalCount, $search, $replacement, $regex, $caseSensitive, $wholeWord, $selectedByPathAndLocale, $deadline): string {
			$key = $path.'|'.($locale ?? '');
			if (null !== $selectedByPathAndLocale && !isset($selectedByPathAndLocale[$key])) {
				return $value;
			}
			$selectedIndices = null === $selectedByPathAndLocale || true === $selectedByPathAndLocale[$key] ?
				null :
				$selectedByPathAndLocale[$key];

			if ($isRichtext) {
				$result = $this->replaceRichtext($value, $search, $replacement, $regex, $caseSensitive, $wholeWord, $selectedIndices, $deadline);
			} else {
				$result = $this->matcher->replace($value, $search, $replacement, $regex, $caseSensitive, $wholeWord, $selectedIndices, $deadline);
			}
			$totalCount += $result['count'];

			return $result['count'] > 0 ? $result['text'] : $value;
		});

		return ['snapshot' => $updated, 'count' => $totalCount];
	}

	/**
	 * @param list<string>|null                               $locales
	 * @param callable(string, ?string, string, bool): string $visitor ($path, $locale, $value, $isRichtext) => newValue
	 */
	private function walkSnapshot(RevisionSnapshot $snapshot, ?array $locales, callable $visitor): RevisionSnapshot
	{
		$blocks = $snapshot->blocks;
		if (is_array($blocks)) {
			foreach ($blocks as $region => $nodes) {
				if (!is_array($nodes)) {
					continue;
				}
				$blocks[$region] = $this->walkNodes($nodes, 'blocks.'.$region, $locales, $visitor);
			}
		}

		$settings = $this->walkSettings($snapshot->settings, 'settings', $locales, $visitor);

		return new RevisionSnapshot($blocks, $settings);
	}

	/**
	 * @param array<mixed>                                    $nodes
	 * @param list<string>|null                               $locales
	 * @param callable(string, ?string, string, bool): string $visitor
	 *
	 * @return array<mixed>
	 */
	private function walkNodes(array $nodes, string $prefix, ?array $locales, callable $visitor): array
	{
		foreach ($nodes as $index => $node) {
			if (!is_array($node)) {
				continue;
			}
			$blockId = is_string($node['id'] ?? null) && '' !== $node['id'] ? $node['id'] : (string) $index;
			$blockPath = $prefix.'.'.$blockId;
			$type = is_string($node['type'] ?? null) ? $node['type'] : '';

			if (is_array($node['content'] ?? null)) {
				$fieldMeta = $this->textFieldsForType($type);
				foreach ($node['content'] as $fieldKey => $fieldValue) {
					if (!is_string($fieldKey) || !isset($fieldMeta[$fieldKey])) {
						continue;
					}
					$isRichtext = 'richtext' === $fieldMeta[$fieldKey];
					$node['content'][$fieldKey] = $this->visitValue(
						$blockPath.'.content.'.$fieldKey,
						$fieldValue,
						$isRichtext,
						$locales,
						$visitor,
					);
				}
			}

			if (is_array($node['children'] ?? null)) {
				$node['children'] = $this->walkNodes($node['children'], $blockPath.'.children', $locales, $visitor);
			}

			$nodes[$index] = $node;
		}

		return $nodes;
	}

	/**
	 * @param array<string,mixed>                             $settings
	 * @param list<string>|null                               $locales
	 * @param callable(string, ?string, string, bool): string $visitor
	 *
	 * @return array<string,mixed>
	 */
	private function walkSettings(array $settings, string $prefix, ?array $locales, callable $visitor): array
	{
		foreach ($settings as $key => $value) {
			$path = $prefix.'.'.$key;
			if (is_array($value) && !isset($value['$type'])) {
				if ('seo' === $key || str_starts_with($prefix, 'settings.seo')) {
					$settings[$key] = $this->walkSettings($value, $path, $locales, $visitor);
				}
				continue;
			}
			if (!in_array($key, self::ALLOWED_SETTINGS_KEYS, true)) {
				continue;
			}
			$settings[$key] = $this->visitValue($path, $value, false, $locales, $visitor);
		}

		return $settings;
	}

	/**
	 * @param list<string>|null                               $locales
	 * @param callable(string, ?string, string, bool): string $visitor
	 */
	private function visitValue(string $path, mixed $value, bool $isRichtext, ?array $locales, callable $visitor): mixed
	{
		if (is_string($value)) {
			return null === $locales ? $visitor($path, null, $value, $isRichtext) : $value;
		}
		if (is_array($value) && 'localized' === ($value['$type'] ?? null) && is_array($value['translations'] ?? null)) {
			foreach ($value['translations'] as $locale => $text) {
				if (!is_string($locale) || !is_string($text)) {
					continue;
				}
				if (null !== $locales && !in_array($locale, $locales, true)) {
					continue;
				}
				$value['translations'][$locale] = $visitor($path, $locale, $text, $isRichtext);
			}
		}

		return $value;
	}

	/** @return array<string,string> fieldKey => fieldType */
	private function textFieldsForType(string $type): array
	{
		$blockType = '' !== $type ? $this->blockTypes->get($type) : null;
		if (null !== $blockType) {
			$fields = [];
			foreach ($blockType->contentFields as $field) {
				if (is_string($field['key'] ?? null) && in_array($field['type'] ?? '', self::ALLOWED_FIELD_TYPES, true)) {
					$fields[$field['key']] = $field['type'];
				}
			}

			return $fields;
		}

		$fallback = [];
		foreach (self::FALLBACK_TEXT_KEYS as $key) {
			$fallback[$key] = 'content' === $key ? 'richtext' : 'text';
		}

		return $fallback;
	}

	private function extractRichtextPlain(string $html): string
	{
		$doc = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
		$parts = [];
		if (null !== $doc->body) {
			$this->collectTextNodes($doc->body, $parts);
		}

		return implode(' ', array_map(static fn (Text $n): string => (string) $n->nodeValue, $parts));
	}

	/**
	 * @param list<int>|null $selectedIndices
	 *
	 * @return array{text:string, count:int}
	 */
	private function replaceRichtext(
		string $html,
		string $search,
		string $replacement,
		bool $regex,
		bool $caseSensitive,
		bool $wholeWord,
		?array $selectedIndices,
		?float $deadline,
	): array {
		$doc = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
		if (null === $doc->body) {
			return ['text' => $html, 'count' => 0];
		}

		$nodes = [];
		$this->collectTextNodes($doc->body, $nodes);
		$globalIndex = 0;
		$totalReplaced = 0;
		$selectedSet = null === $selectedIndices ? null : array_flip($selectedIndices);

		foreach ($nodes as $node) {
			$text = (string) $node->nodeValue;
			$nodeMatches = $this->matcher->findMatches($text, $search, $regex, $caseSensitive, $wholeWord, $deadline);
			if ([] === $nodeMatches) {
				continue;
			}
			$localSelected = [];
			foreach ($nodeMatches as $localIdx => $_) {
				if (null === $selectedSet || isset($selectedSet[$globalIndex])) {
					$localSelected[] = $localIdx;
				}
				++$globalIndex;
			}
			if ([] === $localSelected) {
				continue;
			}
			$res = $this->matcher->replace($text, $search, $replacement, $regex, $caseSensitive, $wholeWord, $localSelected, $deadline);
			if ($res['count'] > 0) {
				$node->nodeValue = $res['text'];
				$totalReplaced += $res['count'];
			}
		}

		if (0 === $totalReplaced) {
			return ['text' => $html, 'count' => 0];
		}

		return ['text' => $doc->body->innerHTML, 'count' => $totalReplaced];
	}

	/** @param list<Text> $out */
	private function collectTextNodes(Node $node, array &$out): void
	{
		$name = strtolower($node->nodeName);
		if ('script' === $name || 'style' === $name) {
			return;
		}
		if ($node instanceof Text) {
			if ('' !== $node->nodeValue) {
				$out[] = $node;
			}

			return;
		}
		foreach ($node->childNodes as $child) {
			$this->collectTextNodes($child, $out);
		}
	}
}
