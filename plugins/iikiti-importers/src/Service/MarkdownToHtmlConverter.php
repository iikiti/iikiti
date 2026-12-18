<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use iikiti\CMS\Url\UriHelper;

/**
 * Lightweight, zero-dependency CommonMark-subset converter for Markdown imports.
 * Output is intended to flow into HtmlToBlocksConverter + BlockTreeSanitizer.
 */
final readonly class MarkdownToHtmlConverter
{
	public function convert(string $markdown): string
	{
		$normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
		$lines = explode("\n", $normalized);
		$count = count($lines);
		$out = [];
		$i = 0;

		while ($i < $count) {
			$line = $lines[$i];

			// Fenced code blocks
			if (1 === preg_match('/^```([a-zA-Z0-9_-]*)\s*$/', $line, $m)) {
				$lang = $m[1];
				$codeLines = [];
				++$i;
				while ($i < $count && 1 !== preg_match('/^```\s*$/', $lines[$i])) {
					$codeLines[] = $lines[$i];
					++$i;
				}
				++$i;
				$classAttr = '' !== $lang ? sprintf(' class="language-%s"', htmlspecialchars($lang, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) : '';
				$out[] = sprintf('<pre><code%s>%s</code></pre>', $classAttr, htmlspecialchars(implode("\n", $codeLines), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
				continue;
			}

			// Blank line
			if ('' === trim($line)) {
				++$i;
				continue;
			}

			// ATX Heading
			if (1 === preg_match('/^(#{1,6})\s+(.*?)\s*#*$/', $line, $m)) {
				$level = strlen($m[1]);
				$out[] = sprintf('<h%d>%s</h%d>', $level, $this->renderInline($m[2]), $level);
				++$i;
				continue;
			}

			// Horizontal rule
			if (1 === preg_match('/^(?:---+|\*\*\*+|___+)\s*$/', trim($line))) {
				$out[] = '<hr>';
				++$i;
				continue;
			}

			// Standalone image paragraph
			if (1 === preg_match('/^!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)\s*$/', trim($line), $m)) {
				$safeSrc = self::sanitizeUrl($m[2]);
				if (null !== $safeSrc) {
					$alt = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
					$src = htmlspecialchars($safeSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
					$title = isset($m[3]) && '' !== $m[3] ? sprintf(' title="%s"', htmlspecialchars($m[3], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) : '';
					$out[] = sprintf('<img src="%s" alt="%s"%s>', $src, $alt, $title);
				}
				++$i;
				continue;
			}

			// GFM Table
			if (
				str_contains($line, '|')
				&& ($i + 1) < $count
				&& 1 === preg_match('/^\|?[\s:\-|]+\|[\s:\-|]*$/', trim($lines[$i + 1]))
				&& str_contains($lines[$i + 1], '-')
			) {
				$headers = $this->splitTableRow($line);
				$i += 2;
				$rows = [];
				while ($i < $count && '' !== trim($lines[$i]) && str_contains($lines[$i], '|')) {
					$rows[] = $this->splitTableRow($lines[$i]);
					++$i;
				}
				$html = '<table><thead><tr>';
				foreach ($headers as $cell) {
					$html .= '<th>'.$this->renderInline($cell).'</th>';
				}
				$html .= '</tr></thead>';
				if ([] !== $rows) {
					$html .= '<tbody>';
					foreach ($rows as $row) {
						$html .= '<tr>';
						foreach ($row as $cell) {
							$html .= '<td>'.$this->renderInline($cell).'</td>';
						}
						$html .= '</tr>';
					}
					$html .= '</tbody>';
				}
				$html .= '</table>';
				$out[] = $html;
				continue;
			}

			// Blockquote
			if (str_starts_with(ltrim($line), '>')) {
				$quoteLines = [];
				while ($i < $count && str_starts_with(ltrim($lines[$i]), '>')) {
					$quoteLines[] = (string) preg_replace('/^\s*>\s?/', '', $lines[$i]);
					++$i;
				}
				$out[] = '<blockquote>'.$this->convert(implode("\n", $quoteLines)).'</blockquote>';
				continue;
			}

			// Unordered list
			if (1 === preg_match('/^\s*[-*+]\s+(.+)$/', $line)) {
				$items = [];
				while ($i < $count && 1 === preg_match('/^\s*[-*+]\s+(.+)$/', $lines[$i], $m)) {
					$items[] = '<li>'.$this->renderInline($m[1]).'</li>';
					++$i;
				}
				$out[] = '<ul>'.implode('', $items).'</ul>';
				continue;
			}

			// Ordered list
			if (1 === preg_match('/^\s*\d+\.\s+(.+)$/', $line)) {
				$items = [];
				while ($i < $count && 1 === preg_match('/^\s*\d+\.\s+(.+)$/', $lines[$i], $m)) {
					$items[] = '<li>'.$this->renderInline($m[1]).'</li>';
					++$i;
				}
				$out[] = '<ol>'.implode('', $items).'</ol>';
				continue;
			}

			// Paragraph (collect contiguous non-block lines)
			$paraLines = [];
			while ($i < $count && '' !== trim($lines[$i]) && !$this->startsBlock($lines, $i)) {
				$paraLines[] = trim($lines[$i]);
				++$i;
			}
			if ([] !== $paraLines) {
				$out[] = '<p>'.$this->renderInline(implode(' ', $paraLines)).'</p>';
			} else {
				// Defensive guard: ensure loop index strictly advances on any unrecognized line.
				$out[] = '<p>'.$this->renderInline(trim($lines[$i])).'</p>';
				++$i;
			}
		}

		return implode("\n", $out);
	}

	/** @param list<string> $lines */
	private function startsBlock(array $lines, int $index): bool
	{
		$line = $lines[$index];
		$trimmed = trim($line);

		if (1 === preg_match('/^```([a-zA-Z0-9_-]*)\s*$/', $line)) {
			return true;
		}
		if (1 === preg_match('/^(#{1,6})\s+/', $line)) {
			return true;
		}
		if (1 === preg_match('/^(?:---+|\*\*\*+|___+)\s*$/', $trimmed)) {
			return true;
		}
		if (1 === preg_match('/^!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)\s*$/', $trimmed)) {
			return true;
		}
		if (
			str_contains($line, '|')
			&& ($index + 1) < count($lines)
			&& 1 === preg_match('/^\|?[\s:\-|]+\|[\s:\-|]*$/', trim($lines[$index + 1]))
			&& str_contains($lines[$index + 1], '-')
		) {
			return true;
		}

		return str_starts_with(ltrim($line), '>')
			|| 1 === preg_match('/^\s*[-*+]\s+(.+)$/', $line)
			|| 1 === preg_match('/^\s*\d+\.\s+(.+)$/', $line);
	}

	/** @return list<string> */
	private function splitTableRow(string $line): array
	{
		$trimmed = trim($line);
		$trimmed = trim($trimmed, '|');

		return array_map('trim', explode('|', $trimmed));
	}

	private function renderInline(string $text): string
	{
		// Escape HTML first; then re-introduce safe inline markup.
		$escaped = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

		// Protect inline code spans from emphasis/link replacements.
		$codeSpans = [];
		$escaped = (string) preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codeSpans): string {
			$placeholder = "\x00CODE".count($codeSpans)."\x00";
			$codeSpans[$placeholder] = '<code>'.$m[1].'</code>';

			return $placeholder;
		}, $escaped);

		// Images
		$escaped = (string) preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', static function (array $m): string {
			$safeSrc = self::sanitizeUrl(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if (null === $safeSrc) {
				return $m[1];
			}

			return sprintf('<img src="%s" alt="%s">', htmlspecialchars($safeSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		}, $escaped);

		// Links
		$escaped = (string) preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
			$safeHref = self::sanitizeUrl(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if (null === $safeHref) {
				return $m[1];
			}

			return sprintf('<a href="%s">%s</a>', htmlspecialchars($safeHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $m[1]);
		}, $escaped);

		// Bold / italic
		$escaped = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped);
		$escaped = (string) preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $escaped);
		$escaped = (string) preg_replace('/\*([^*\s][^*]*)\*/', '<em>$1</em>', $escaped);
		$escaped = (string) preg_replace('/(?<![a-zA-Z0-9])_([^_\s][^_]*)_(?![a-zA-Z0-9])/', '<em>$1</em>', $escaped);

		return strtr($escaped, $codeSpans);
	}

	/**
	 * Allows safe absolute web URLs and relative archive asset paths while
	 * rejecting dangerous schemes (`javascript:`, `data:`, `vbscript:`, etc.).
	 */
	private static function sanitizeUrl(string $raw): ?string
	{
		$trimmed = trim($raw);
		if ('' === $trimmed || 1 === preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
			return null;
		}
		if (str_contains($trimmed, ':')) {
			return UriHelper::sanitizeWebUrl($trimmed);
		}
		if (str_starts_with($trimmed, '//')) {
			return null;
		}

		return $trimmed;
	}
}
