<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Sanitize;

use iikiti\CMS\Url\UriHelper;

/**
 * Strict server-side HTML5 sanitizer for user-generated comments using PHP 8.4
 * \Dom\HTMLDocument. Permits ONLY the confirmed Tiptap basic style allowlist:
 * bold, underline, italic, superscript, strikeout, subscript, inline code,
 * blockquote, paragraphs/line breaks, and links (with forced rel="ugc nofollow noopener noreferrer").
 * Strips all media/upload/active elements (img, picture, video, audio, svg, script, iframe, etc.).
 */
final class CommentHtmlSanitizer
{
	/** @var array<string, true> */
	private const ALLOWED_TAGS = [
		'p' => true,
		'br' => true,
		'strong' => true,
		'b' => true,
		'em' => true,
		'i' => true,
		'u' => true,
		's' => true,
		'del' => true,
		'sup' => true,
		'sub' => true,
		'code' => true,
		'blockquote' => true,
		'a' => true,
	];

	/** @var array<string, true> */
	private const DROP_SUBTREE_TAGS = [
		'script' => true,
		'style' => true,
		'iframe' => true,
		'object' => true,
		'embed' => true,
		'svg' => true,
		'math' => true,
		'img' => true,
		'picture' => true,
		'figure' => true,
		'video' => true,
		'audio' => true,
		'source' => true,
		'form' => true,
		'input' => true,
		'button' => true,
		'textarea' => true,
		'select' => true,
		'template' => true,
		'noscript' => true,
	];

	/**
	 * @return array{html: string, text: string}
	 */
	#[\NoDiscard]
	public function sanitize(string $input): array
	{
		$trimmed = trim($input);
		if ('' === $trimmed) {
			return ['html' => '', 'text' => ''];
		}

		// If the input contains no HTML tags (e.g. plain-text fallback textarea),
		// wrap paragraphs safely so it renders consistently with Tiptap HTML.
		if (!str_contains($trimmed, '<') && !str_contains($trimmed, '>')) {
			$escaped = htmlspecialchars($trimmed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$split = preg_split('/\R{2,}/', $escaped);
			$paragraphs = is_array($split) ? $split : [$escaped];
			$wrappedParagraphs = array_map(
				static fn (string $p): string => '<p>'.str_replace(["\r\n", "\r", "\n"], '<br>', $p).'</p>',
				$paragraphs,
			);

			return [
				'html' => implode('', $wrappedParagraphs),
				'text' => trim((string) preg_replace('/\s+/u', ' ', $trimmed)),
			];
		}

		$wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$trimmed.'</body></html>';
		$dom = \Dom\HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
		$body = $dom->body;
		if (!$body instanceof \Dom\Element) {
			return ['html' => '', 'text' => ''];
		}

		$this->sanitizeChildren($body);

		$html = '';
		foreach ($body->childNodes as $child) {
			$html .= $dom->saveHtml($child);
		}

		$text = trim((string) preg_replace('/\s+/u', ' ', $body->textContent ?? ''));

		return [
			'html' => trim($html),
			'text' => $text,
		];
	}

	private function sanitizeChildren(\Dom\Node $parent): void
	{
		$children = [];
		foreach ($parent->childNodes as $child) {
			$children[] = $child;
		}

		foreach ($children as $child) {
			if ($child instanceof \Dom\Text) {
				continue;
			}
			if (!$child instanceof \Dom\Element) {
				$parent->removeChild($child);
				continue;
			}

			$tag = strtolower($child->tagName);
			if (isset(self::DROP_SUBTREE_TAGS[$tag])) {
				$parent->removeChild($child);
				continue;
			}

			if (!isset(self::ALLOWED_TAGS[$tag])) {
				$this->sanitizeChildren($child);
				while ($child->firstChild instanceof \Dom\Node) {
					$parent->insertBefore($child->firstChild, $child);
				}
				$parent->removeChild($child);
				continue;
			}

			$this->sanitizeAttributes($child, $tag);
			$this->sanitizeChildren($child);
		}
	}

	private function sanitizeAttributes(\Dom\Element $element, string $tag): void
	{
		$allowed = [];

		if ('a' === $tag) {
			$href = $element->getAttribute('href') ?? '';
			$safeHref = $this->sanitizeHref($href);
			if (null !== $safeHref) {
				$allowed['href'] = $safeHref;
				$allowed['rel'] = 'ugc nofollow noopener noreferrer';
			}
			$title = trim($element->getAttribute('title') ?? '');
			if ('' !== $title) {
				$allowed['title'] = mb_substr($title, 0, 200);
			}
		}

		$attrNames = [];
		foreach ($element->attributes as $attr) {
			$attrNames[] = $attr->name;
		}
		foreach ($attrNames as $name) {
			$element->removeAttribute($name);
		}
		foreach ($allowed as $name => $value) {
			$element->setAttribute($name, $value);
		}
	}

	private function sanitizeHref(string $href): ?string
	{
		$trimmed = trim($href);
		if ('' === $trimmed) {
			return null;
		}

		// Strip ASCII control characters that could smuggle schemes.
		$cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $trimmed) ?? '';

		return UriHelper::sanitizeWebUrl($cleaned, ['http', 'https', 'mailto'], allowRootRelative: false);
	}
}
