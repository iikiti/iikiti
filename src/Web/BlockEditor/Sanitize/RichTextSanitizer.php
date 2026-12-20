<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Sanitize;

use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;

/**
 * Strict server-side HTML5 rich-text sanitizer built on `\DOMDocument`.
 * Strips active content (`script`, `style`, `iframe`, `svg`, `math`, event
 * handlers, `javascript:`/`data:`/`vbscript:` URIs) while preserving safe
 * editorial formatting produced by Tiptap.
 */
final class RichTextSanitizer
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
		'code' => true,
		'pre' => true,
		'blockquote' => true,
		'ul' => true,
		'ol' => true,
		'li' => true,
		'h1' => true,
		'h2' => true,
		'h3' => true,
		'h4' => true,
		'h5' => true,
		'h6' => true,
		'a' => true,
		'span' => true,
		'hr' => true,
		'iikiti-token' => true,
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
		'form' => true,
		'input' => true,
		'button' => true,
		'textarea' => true,
		'select' => true,
		'template' => true,
		'noscript' => true,
	];

	#[\NoDiscard]
	public function sanitize(string $html): string
	{
		$trimmed = trim($html);
		if ('' === $trimmed) {
			return '';
		}

		$wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$trimmed.'</body></html>';
		$dom = \Dom\HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
		$body = $dom->body;
		if (!$body instanceof \Dom\Element) {
			return '';
		}

		$this->sanitizeChildren($body);

		$out = '';
		foreach ($body->childNodes as $child) {
			$out .= $dom->saveHtml($child);
		}

		return trim($out);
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
				// Unwrap disallowed non-dangerous container tags so text is preserved.
				$this->sanitizeChildren($child);
				while ($child->firstChild instanceof \Dom\Node) {
					$parent->insertBefore($child->firstChild, $child);
				}
				$parent->removeChild($child);
				continue;
			}

			if ('iikiti-token' === $tag) {
				$this->sanitizeAttributes($child, $tag);
				// Always strip children of <iikiti-token> so it remains an atomic void-like token element.
				while ($child->firstChild instanceof \Dom\Node) {
					$child->removeChild($child->firstChild);
				}
				if (!$child->hasAttribute('data-token')) {
					$parent->removeChild($child);
				}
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
			}
			$title = trim($element->getAttribute('title') ?? '');
			if ('' !== $title) {
				$allowed['title'] = $title;
			}
			$target = trim($element->getAttribute('target') ?? '');
			if (in_array($target, ['_blank', '_self'], true)) {
				$allowed['target'] = $target;
				if ('_blank' === $target) {
					$allowed['rel'] = 'noopener noreferrer';
				}
			}
		} elseif ('span' === $tag) {
			$lang = trim($element->getAttribute('lang') ?? '');
			if ('' !== $lang) {
				try {
					$tagObj = LocaleTag::tryFromString($lang);
				} catch (\InvalidArgumentException) {
					$tagObj = null;
				}
				if (null !== $tagObj) {
					$allowed['lang'] = $tagObj->getTag();
				}
			}
		} elseif ('iikiti-token' === $tag) {
			$token = trim($element->getAttribute('data-token') ?? '');
			if ('' !== $token && 1 === preg_match(DynamicVariableResolver::TOKEN_BODY_PATTERN, $token)) {
				$allowed['data-token'] = $token;
				$format = trim($element->getAttribute('data-format') ?? '');
				if ('' !== $format && 1 === preg_match(DynamicVariableResolver::FORMAT_PATTERN, $format)) {
					$allowed['data-format'] = $format;
				}
				if ($element->hasAttribute('data-fallback')) {
					$allowed['data-fallback'] = $element->getAttribute('data-fallback') ?? '';
				}
			}
		}

		$names = [];
		foreach ($element->attributes as $attr) {
			$names[] = $attr->name;
		}
		foreach ($names as $name) {
			$element->removeAttribute($name);
		}
		foreach ($allowed as $name => $value) {
			$element->setAttribute($name, $value);
		}
	}

	private function sanitizeHref(string $raw): ?string
	{
		// Strip ASCII control characters and whitespace tricks (e.g. "java\tscript:") before validating.
		$cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($raw));
		if (!is_string($cleaned) || '' === $cleaned) {
			return null;
		}

		return UriHelper::sanitizeWebUrl(
			$cleaned,
			['http', 'https', 'mailto'],
			allowRootRelative: true,
			allowFragmentOnly: true,
			allowRelativePath: true,
		);
	}
}
