<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

/**
 * Literal and bounded opt-in regex matcher/replacer.
 *
 * Literal mode treats `$0`/`$1`/`\1` in replacements as plain text. Regex mode
 * compiles with a fixed `~` delimiter and `u` (+ optional `i`) only, enforces
 * length, PCRE backtrack/recursion limits, and a per-run wall-clock budget.
 */
final class TextMatcher
{
	public const MAX_REGEX_LENGTH = 256;
	public const MAX_REPLACEMENT_BYTES = 10240;
	private const BACKTRACK_LIMIT = 50000;
	private const RECURSION_LIMIT = 2000;
	private const WALL_CLOCK_BUDGET_SECONDS = 5.0;

	public function validate(string $search, bool $regex, ?string $replacement = null): void
	{
		if ('' === $search) {
			throw new \InvalidArgumentException('Search query must not be empty.');
		}
		if (null !== $replacement && strlen($replacement) > self::MAX_REPLACEMENT_BYTES) {
			throw new \InvalidArgumentException(sprintf('Replacement text exceeds %d bytes.', self::MAX_REPLACEMENT_BYTES));
		}
		if (!$regex) {
			return;
		}
		if (strlen($search) > self::MAX_REGEX_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Regex pattern exceeds %d characters.', self::MAX_REGEX_LENGTH));
		}
		$this->compile($search, true, false);
	}

	/**
	 * @return list<array{index:int, matched:string, offset:int, length:int, before:string, after:string}>
	 */
	public function findMatches(string $text, string $search, bool $regex, bool $caseSensitive, bool $wholeWord, ?float $deadline = null): array
	{
		$this->checkDeadline($deadline);
		$compiled = $this->compile($search, $regex, $caseSensitive, $wholeWord);
		$matches = $this->runPreg(static function () use ($compiled, $text): array {
			$found = [];
			$ok = @preg_match_all($compiled, $text, $found, PREG_OFFSET_CAPTURE);
			if (false === $ok || PREG_NO_ERROR !== preg_last_error()) {
				throw new \InvalidArgumentException('Regex execution failed or exceeded safety limits.');
			}

			return $found[0] ?? [];
		});

		$results = [];
		foreach ($matches as $index => $match) {
			$matched = (string) $match[0];
			$offset = (int) $match[1];
			$length = strlen($matched);
			$results[] = [
				'index' => $index,
				'matched' => $matched,
				'offset' => $offset,
				'length' => $length,
				'before' => $this->snippet(substr($text, max(0, $offset - 40), min(40, $offset)), true),
				'after' => $this->snippet(substr($text, $offset + $length, 40), false),
			];
		}

		return $results;
	}

	/**
	 * @param list<int>|null $selectedIndices null means replace every match in $text
	 *
	 * @return array{text:string, count:int}
	 */
	public function replace(
		string $text,
		string $search,
		string $replacement,
		bool $regex,
		bool $caseSensitive,
		bool $wholeWord,
		?array $selectedIndices = null,
		?float $deadline = null,
	): array {
		$this->validate($search, $regex, $replacement);
		$this->checkDeadline($deadline);
		$compiled = $this->compile($search, $regex, $caseSensitive, $wholeWord);
		$selectedSet = null === $selectedIndices ? null : array_flip($selectedIndices);

		$count = 0;
		$index = 0;
		$updated = $this->runPreg(static function () use ($compiled, $text, $replacement, $regex, $selectedSet, &$count, &$index): string {
			$result = @preg_replace_callback($compiled, static function (array $m) use ($replacement, $regex, $selectedSet, &$count, &$index): string {
				$current = $index++;
				if (null !== $selectedSet && !isset($selectedSet[$current])) {
					return $m[0];
				}
				++$count;
				if (!$regex) {
					return $replacement;
				}

				return preg_replace_callback('/\$(\d+)/', static fn (array $ref): string => $m[(int) $ref[1]] ?? '', $replacement) ?? $replacement;
			}, $text);

			if (!is_string($result) || PREG_NO_ERROR !== preg_last_error()) {
				throw new \InvalidArgumentException('Regex replacement failed or exceeded safety limits.');
			}

			return $result;
		});

		return ['text' => $updated, 'count' => $count];
	}

	public function deadline(): float
	{
		return microtime(true) + self::WALL_CLOCK_BUDGET_SECONDS;
	}

	/** Extracts a >=3 char literal run from a simple regex for SQL ILIKE prefiltering, if safe. */
	public function extractRegexLiteralHint(string $pattern): ?string
	{
		$cleaned = preg_replace('/\\\\.|\[[^\]]*\]|\([^)]*\)|[.^$*+?{}|\\\\]/', "\n", $pattern) ?? '';
		$best = '';
		foreach (explode("\n", $cleaned) as $part) {
			if (strlen($part) > strlen($best)) {
				$best = $part;
			}
		}

		return strlen($best) >= 3 ? $best : null;
	}

	private function compile(string $search, bool $regex, bool $caseSensitive, bool $wholeWord = false): string
	{
		if ($regex) {
			$escaped = str_replace('~', '\~', $search);
			$flags = 'u'.($caseSensitive ? '' : 'i');
			$compiled = '~'.$escaped.'~'.$flags;
			if (false === @preg_match($compiled, '')) {
				throw new \InvalidArgumentException('Invalid regular expression.');
			}

			return $compiled;
		}

		$body = preg_quote($search, '~');
		if ($wholeWord) {
			$body = '(?<![\p{L}\p{N}_])'.$body.'(?![\p{L}\p{N}_])';
		}

		return '~'.$body.'~u'.($caseSensitive ? '' : 'i');
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $fn
	 *
	 * @return T
	 */
	private function runPreg(callable $fn): mixed
	{
		$prevBacktrack = ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
		$prevRecursion = ini_set('pcre.recursion_limit', (string) self::RECURSION_LIMIT);
		try {
			return $fn();
		} finally {
			if (false !== $prevBacktrack) {
				ini_set('pcre.backtrack_limit', $prevBacktrack);
			}
			if (false !== $prevRecursion) {
				ini_set('pcre.recursion_limit', $prevRecursion);
			}
		}
	}

	private function checkDeadline(?float $deadline): void
	{
		if (null !== $deadline && microtime(true) > $deadline) {
			throw new \RuntimeException('Search operation exceeded its time budget.');
		}
	}

	private function snippet(string $raw, bool $leading): string
	{
		$clean = preg_replace('/\s+/u', ' ', $raw) ?? $raw;
		if ('' === $clean) {
			return '';
		}

		return $leading ? '…'.ltrim($clean) : rtrim($clean).'…';
	}
}
