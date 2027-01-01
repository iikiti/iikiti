<?php

declare(strict_types=1);

namespace iikiti\Extension\Embeds\Embed;

use iikiti\CMS\Url\UriHelper;

/**
 * Strict HTML5 DOM allow-list sanitizer for external oEmbed HTML fragments.
 *
 * Prevents compromised or future oEmbed providers from injecting `<script>`,
 * inline styles, event handlers, or non-HTTPS / cross-host iframe sources.
 */
final readonly class EmbedHtmlSanitizer
{
	private const array ALLOWED_TAGS = [
		'blockquote',
		'p',
		'a',
		'br',
		'span',
		'em',
		'strong',
		'time',
		'iframe',
	];

	private const array REMOVE_WITH_SUBTREE = [
		'script',
		'style',
		'object',
		'embed',
		'svg',
		'math',
		'template',
		'noscript',
		'form',
		'input',
		'button',
		'textarea',
		'select',
		'meta',
		'link',
		'base',
	];

	/** @var array<string, list<string>> */
	private const array ALLOWED_ATTRIBUTES = [
		'blockquote' => ['class', 'lang', 'dir', 'cite', 'data-twitter-extracted-i18n-region', 'data-bluesky-uri', 'data-bluesky-cid'],
		'p' => ['class', 'lang', 'dir'],
		'a' => ['href', 'class', 'rel', 'target', 'title'],
		'span' => ['class', 'lang', 'dir'],
		'time' => ['datetime', 'class'],
		'iframe' => ['src', 'width', 'height', 'title', 'allowfullscreen', 'loading', 'referrerpolicy'],
	];

	private const array URL_ATTRIBUTES = ['href', 'src', 'cite'];

	public function sanitize(string $html, string $allowedHost): string
	{
		if ('' === trim($html)) {
			return '';
		}

		try {
			$doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
		} catch (\Throwable) {
			return '';
		}

		$body = $doc->body;
		if (null === $body) {
			return '';
		}

		$this->sanitizeChildren($body, $allowedHost);

		$result = trim($body->innerHTML);

		return '' !== $result ? $result : '';
	}

	private function sanitizeChildren(\Dom\Node $parent, string $allowedHost): void
	{
		$nodes = [];
		foreach ($parent->childNodes as $child) {
			$nodes[] = $child;
		}

		foreach ($nodes as $node) {
			if ($node instanceof \Dom\Comment) {
				$parent->removeChild($node);
				continue;
			}

			if (!$node instanceof \Dom\Element) {
				continue;
			}

			$tag = strtolower($node->localName);
			if (in_array($tag, self::REMOVE_WITH_SUBTREE, true)) {
				$parent->removeChild($node);
				continue;
			}

			if (!in_array($tag, self::ALLOWED_TAGS, true)) {
				// Unwrap disallowed container tags while sanitizing their children.
				$this->sanitizeChildren($node, $allowedHost);
				while (null !== $node->firstChild) {
					$parent->insertBefore($node->firstChild, $node);
				}
				$parent->removeChild($node);
				continue;
			}

			$allowedAttrs = self::ALLOWED_ATTRIBUTES[$tag] ?? [];
			$attrNames = [];
			foreach ($node->attributes as $attr) {
				$attrNames[] = $attr->localName;
			}
			foreach ($attrNames as $attrName) {
				$lower = strtolower($attrName);
				if (str_starts_with($lower, 'on') || 'style' === $lower || !in_array($lower, $allowedAttrs, true)) {
					$node->removeAttribute($attrName);
					continue;
				}
				if (in_array($lower, self::URL_ATTRIBUTES, true)) {
					$rawUrl = (string) $node->getAttribute($attrName);
					$sanitizedUrl = UriHelper::sanitizeWebUrl($rawUrl, ['https'], allowRootRelative: false);
					if (null === $sanitizedUrl) {
						$node->removeAttribute($attrName);
						continue;
					}
					if ('src' === $lower || 'cite' === $lower) {
						$parsed = UriHelper::parseAbsoluteAuthorityUrl($sanitizedUrl, ['https']);
						$urlHost = null !== $parsed ? strtolower((string) $parsed->getAsciiHost()) : '';
						if (!$this->hostMatches($urlHost, $allowedHost)) {
							$node->removeAttribute($attrName);
							continue;
						}
					}
					$node->setAttribute($attrName, $sanitizedUrl);
				}
			}

			if ('iframe' === $tag) {
				$src = (string) $node->getAttribute('src');
				if ('' === $src) {
					$parent->removeChild($node);
					continue;
				}
				$node->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups');
				$node->setAttribute('referrerpolicy', 'no-referrer');
			} elseif ('a' === $tag && '' !== (string) $node->getAttribute('href')) {
				$node->setAttribute('rel', 'noopener noreferrer');
				$node->setAttribute('target', '_blank');
			}

			$this->sanitizeChildren($node, $allowedHost);
		}
	}

	private function hostMatches(string $host, string $known): bool
	{
		$normalizedHost = (string) preg_replace('/^www\./', '', strtolower(trim($host)));
		$normalizedKnown = (string) preg_replace('/^www\./', '', strtolower(trim($known)));
		if ('' === $normalizedHost || '' === $normalizedKnown) {
			return false;
		}

		return $normalizedHost === $normalizedKnown || str_ends_with($normalizedHost, '.'.$normalizedKnown);
	}
}
