<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Url\UriHelper;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Batched, XSS-safe resolver for `{{namespace.key}}` and
 * `{{namespace.key|format}}` dynamic variable tokens inside block trees.
 */
final class DynamicVariableResolver implements ResetInterface
{
	public const TOKEN_PATTERN = '/\{\{([a-z][a-z0-9_.-]{1,120})(?:\|([a-z][a-z0-9_-]{1,32}))?\}\}/';

	/** @var list<string> */
	private const ALLOWED_HTML_TAGS = ['a', 'span', 'br', 'address', 'time'];

	/** @var list<string> */
	private const ALLOWED_HTML_ATTRIBUTES = ['href', 'itemprop', 'itemscope', 'itemtype', 'class', 'datetime'];

	/** @var list<string> */
	private const DROP_SUBTREE_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'textarea', 'title'];

	/** @var array<int, array<string, string>> */
	private array $resolvedValues = [];

	/** @var array<int, array<string, true>> */
	private array $htmlTokens = [];

	public function __construct(
		private readonly DynamicVariableRegistry $registry,
	) {
	}

	public function reset(): void
	{
		$this->resolvedValues = [];
		$this->htmlTokens = [];
	}

	/**
	 * Extract unique parsed tokens from a string.
	 *
	 * @return list<array{token:string, namespace:string, key:string, format:?string}>
	 */
	public function extractTokens(string $text): array
	{
		if (!str_contains($text, '{{')) {
			return [];
		}

		if (1 > preg_match_all(self::TOKEN_PATTERN, $text, $matches, PREG_SET_ORDER)) {
			return [];
		}

		$found = [];
		foreach ($matches as $match) {
			$fullKey = $match[1];
			$format = isset($match[2]) ? $match[2] : null;
			$dotPos = strpos($fullKey, '.');
			if (false === $dotPos || $dotPos < 1 || $dotPos >= strlen($fullKey) - 1) {
				continue;
			}
			$namespace = substr($fullKey, 0, $dotPos);
			$key = substr($fullKey, $dotPos + 1);
			$tokenBody = null !== $format ? $fullKey.'|'.$format : $fullKey;
			$found[$tokenBody] = [
				'token' => $tokenBody,
				'namespace' => $namespace,
				'key' => $key,
				'format' => $format,
			];
		}

		return array_values($found);
	}

	/**
	 * Extract all unique tokens from a block tree.
	 *
	 * @param list<array<string, mixed>> $nodes
	 *
	 * @return list<array{token:string, namespace:string, key:string, format:?string}>
	 */
	public function extractTokensFromTree(array $nodes): array
	{
		$collected = [];
		$walk = function (array $list) use (&$walk, &$collected): void {
			foreach ($list as $node) {
				if (!is_array($node)) {
					continue;
				}
				if (is_array($node['content'] ?? null)) {
					foreach ($node['content'] as $value) {
						if (is_string($value) && str_contains($value, '{{')) {
							foreach ($this->extractTokens($value) as $token) {
								$collected[$token['token']] = $token;
							}
						}
					}
				}
				if (is_array($node['children'] ?? null)) {
					$walk($node['children']);
				}
			}
		};

		$walk($nodes);

		return array_values($collected);
	}

	/**
	 * Warm all dynamic variable tokens referenced in a block tree in a single
	 * batched call per provider namespace, returning cache tags to attach to
	 * the rendered fragment/page.
	 *
	 * @param list<array<string, mixed>> $nodes
	 *
	 * @return list<string>
	 */
	public function warmForTree(array $nodes, ?Site $site): array
	{
		$tokens = $this->extractTokensFromTree($nodes);
		if ([] === $tokens) {
			return [];
		}

		return $this->warmTokens($tokens, $site);
	}

	/**
	 * Resolve dynamic variable tokens in plain text or rich-text HTML.
	 */
	public function resolveText(string $text, ?Site $site, bool $allowHtml = false, bool $editorMode = false): string
	{
		if (!str_contains($text, '{{')) {
			return $text;
		}

		$tokens = $this->extractTokens($text);
		if ([] === $tokens) {
			return $text;
		}

		$this->warmTokens($tokens, $site);
		if ($allowHtml && str_contains($text, '<')) {
			return $this->resolveRichHtml($text, $site, $editorMode);
		}

		return $this->replaceTokensInString($text, $this->siteKey($site), $allowHtml, $editorMode);
	}

	/**
	 * DOM-aware rich HTML token resolution: expands HTML-typed tokens only
	 * inside text nodes (never inside attributes) and re-validates `href`/`src`
	 * attributes after plain-text token expansion to prevent `javascript:` URI
	 * injection and attribute breakout.
	 */
	private function resolveRichHtml(string $html, ?Site $site, bool $editorMode): string
	{
		$siteKey = $this->siteKey($site);
		$doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body><div id="__dv_rich_root">'.$html.'</div></body></html>', \LIBXML_NOERROR);
		$root = $doc->getElementById('__dv_rich_root');
		if (!$root instanceof \Dom\Element) {
			return $this->replaceTokensInString($html, $siteKey, false, $editorMode);
		}

		$this->resolveDomSubtree($doc, $root, $siteKey, $editorMode);

		return $root->innerHTML;
	}

	private function resolveDomSubtree(\Dom\HTMLDocument $doc, \Dom\Node $parent, int $siteKey, bool $editorMode): void
	{
		$children = [];
		foreach ($parent->childNodes as $child) {
			$children[] = $child;
		}

		foreach ($children as $child) {
			if ($child instanceof \Dom\Text) {
				$text = $child->nodeValue ?? '';
				if (!str_contains($text, '{{')) {
					continue;
				}
				$expanded = $this->replaceTokensInString($text, $siteKey, true, $editorMode);
				if (!str_contains($expanded, '<')) {
					$child->nodeValue = html_entity_decode($expanded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					continue;
				}
				$fragDoc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body><div id="__dv_frag">'.$expanded.'</div></body></html>', \LIBXML_NOERROR);
				$fragRoot = $fragDoc->getElementById('__dv_frag');
				if ($fragRoot instanceof \Dom\Element) {
					foreach ($fragRoot->childNodes as $fragChild) {
						$parent->insertBefore($doc->importNode($fragChild, true), $child);
					}
					$parent->removeChild($child);
				}
				continue;
			}

			if ($child instanceof \Dom\Element) {
				$attrs = [];
				foreach ($child->attributes as $attr) {
					$attrs[] = $attr;
				}
				foreach ($attrs as $attr) {
					$val = $attr->value;
					if (!str_contains($val, '{{')) {
						continue;
					}
					// Never allow HTML-formatted tokens inside attributes (plain text only).
					$resolved = $this->replaceTokensInString($val, $siteKey, false, $editorMode);
					$attrName = strtolower($attr->name);
					if (in_array($attrName, ['href', 'src'], true)) {
						if ('' === trim($resolved) || !$this->isAllowedUrl(trim($resolved))) {
							$child->removeAttribute($attr->name);
							continue;
						}
					}
					$child->setAttribute($attr->name, $resolved);
				}

				$this->resolveDomSubtree($doc, $child, $siteKey, $editorMode);
			}
		}
	}

	private function replaceTokensInString(string $text, int $siteKey, bool $allowHtml, bool $editorMode): string
	{
		return (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			function (array $match) use ($siteKey, $allowHtml, $editorMode): string {
				$fullKey = $match[1];
				$format = isset($match[2]) ? $match[2] : null;
				$tokenBody = null !== $format ? $fullKey.'|'.$format : $fullKey;

				if (!array_key_exists($tokenBody, $this->resolvedValues[$siteKey] ?? [])) {
					return $editorMode ? $match[0] : '';
				}

				$resolved = $this->resolvedValues[$siteKey][$tokenBody];
				$isHtml = isset($this->htmlTokens[$siteKey][$tokenBody]);

				if (!$allowHtml) {
					return $isHtml ? trim(strip_tags($resolved)) : $resolved;
				}

				if ($isHtml) {
					return $this->sanitizeAllowedHtml($resolved);
				}

				return htmlspecialchars($resolved, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			},
			$text,
		);
	}

	/**
	 * Resolve dynamic variable tokens in a URL field and strictly validate the
	 * resulting URL via {@see UriHelper}.
	 */
	public function resolveUrl(string $value, ?Site $site): string
	{
		if (!str_contains($value, '{{')) {
			return $value;
		}

		$resolved = trim($this->resolveText($value, $site, allowHtml: false, editorMode: false));
		if ('' === $resolved) {
			return '';
		}

		return $this->isAllowedUrl($resolved) ? $resolved : '';
	}

	/**
	 * @param list<array{token:string, namespace:string, key:string, format:?string}> $tokens
	 *
	 * @return list<string>
	 */
	private function warmTokens(array $tokens, ?Site $site): array
	{
		$siteKey = $this->siteKey($site);
		$byNamespace = [];
		foreach ($tokens as $token) {
			if (array_key_exists($token['token'], $this->resolvedValues[$siteKey] ?? [])) {
				continue;
			}
			$byNamespace[$token['namespace']][] = [
				'token' => $token['token'],
				'key' => $token['key'],
				'format' => $token['format'],
			];
		}

		$cacheTags = [];
		foreach ($byNamespace as $namespace => $requests) {
			$provider = $this->registry->getProvider($namespace);
			if (null === $provider) {
				continue;
			}
			try {
				$result = $provider->resolveBatch($requests, $site);
				foreach ($result->values as $tokenBody => $resolvedValue) {
					$this->resolvedValues[$siteKey][$tokenBody] = $resolvedValue;
				}
				foreach (array_keys($result->htmlTokens) as $tokenBody) {
					$this->htmlTokens[$siteKey][$tokenBody] = true;
				}
				foreach ($result->cacheTags as $tag) {
					$cacheTags[$tag] = true;
				}
			} catch (\Throwable) {
				// Fail-safe: a throwing provider must not break page rendering.
			}
		}

		return array_keys($cacheTags);
	}

	private function siteKey(?Site $site): int
	{
		return null !== $site && null !== $site->getId() ? (int) $site->getId() : 0;
	}

	private function isAllowedUrl(string $url): bool
	{
		if (UriHelper::isSafeInternalPath($url)) {
			return true;
		}

		$lower = strtolower($url);
		if (str_starts_with($lower, 'mailto:')) {
			if (1 === preg_match('/[\x00-\x1F\x7F]/', $url)) {
				return false;
			}
			$address = substr($url, 7);
			$qPos = strpos($address, '?');
			$email = false !== $qPos ? substr($address, 0, $qPos) : $address;

			return '' !== $email && false !== filter_var($email, FILTER_VALIDATE_EMAIL);
		}
		if (str_starts_with($lower, 'tel:')) {
			$number = substr($url, 4);

			return 1 === preg_match('/^[+0-9().\-\s]{3,32}$/', $number);
		}

		return null !== UriHelper::parseAbsoluteAuthorityUrl($url, ['http', 'https'], allowCredentials: false, maxLength: 2048);
	}

	private function sanitizeAllowedHtml(string $html): string
	{
		if ('' === trim($html)) {
			return '';
		}

		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8" ?><div id="__dv_root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		$root = $dom->getElementById('__dv_root');
		if (!$root instanceof \DOMElement) {
			return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}

		$this->sanitizeDomChildren($root);

		$output = '';
		foreach ($root->childNodes as $child) {
			$output .= $dom->saveHTML($child);
		}

		return $output;
	}

	private function sanitizeDomChildren(\DOMNode $parent): void
	{
		$children = [];
		foreach ($parent->childNodes as $child) {
			$children[] = $child;
		}

		foreach ($children as $child) {
			if ($child instanceof \DOMText) {
				continue;
			}
			if (!$child instanceof \DOMElement) {
				$parent->removeChild($child);
				continue;
			}

			$tag = strtolower($child->tagName);
			if (!in_array($tag, self::ALLOWED_HTML_TAGS, true)) {
				// Unwrap disallowed tags (drop script/style content completely).
				if (in_array($tag, self::DROP_SUBTREE_TAGS, true)) {
					$parent->removeChild($child);
					continue;
				}
				$this->sanitizeDomChildren($child);
				while (null !== $child->firstChild) {
					$parent->insertBefore($child->firstChild, $child);
				}
				$parent->removeChild($child);
				continue;
			}

			$attrs = [];
			foreach ($child->attributes as $attr) {
				$attrs[] = $attr;
			}
			foreach ($attrs as $attr) {
				$name = strtolower($attr->nodeName);
				if (!in_array($name, self::ALLOWED_HTML_ATTRIBUTES, true)) {
					$child->removeAttribute($attr->nodeName);
					continue;
				}
				if ('href' === $name && !$this->isAllowedUrl(trim($attr->nodeValue ?? ''))) {
					$child->removeAttribute($attr->nodeName);
				}
			}

			$this->sanitizeDomChildren($child);
		}
	}
}
