<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\BlockEditor\Render\RenderCacheTagCollector;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Batched, XSS-safe, zero-SSTI resolver for `{{namespace.key}}`,
 * `{{namespace.key|format}}`, and `<iikiti-token>` inline dynamic data tokens.
 */
final class DynamicVariableResolver implements ResetInterface
{
	public const TOKEN_PATTERN = '/\{\{([a-z][a-z0-9_.-]{1,120})(?:\|([a-z][a-z0-9_-]{1,32}))?\}\}/';

	public const TOKEN_BODY_PATTERN = '/^[a-z][a-z0-9_.-]{1,120}$/D';

	public const FORMAT_PATTERN = '/^[a-z][a-z0-9_-]{1,32}$/D';

	/** @var list<string> */
	private const ALLOWED_HTML_TAGS = ['a', 'span', 'br', 'address', 'time'];

	/** @var list<string> */
	private const ALLOWED_HTML_ATTRIBUTES = ['href', 'itemprop', 'itemscope', 'itemtype', 'class', 'datetime'];

	/** @var list<string> */
	private const DROP_SUBTREE_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'textarea', 'title'];

	/** @var array<string, array<string, string>> */
	private array $resolvedValues = [];

	/** @var array<string, array<string, true>> */
	private array $htmlTokens = [];

	/** @var array<string, array{cacheTags:array<string,true>, cacheable:bool, uncacheableReasons:array<string,true>, maxAge:?int}> */
	private array $cacheMeta = [];

	/** @var array<int, array<string, string>> site-scoped memoization for non-context-aware providers */
	private array $siteResolvedValues = [];

	/** @var array<int, array<string, true>> */
	private array $siteHtmlTokens = [];

	/** @var array<int, list<string>> */
	private array $siteCacheTags = [];

	public function __construct(
		private readonly DynamicVariableRegistry $registry,
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	public function reset(): void
	{
		$this->resolvedValues = [];
		$this->htmlTokens = [];
		$this->cacheMeta = [];
		$this->siteResolvedValues = [];
		$this->siteHtmlTokens = [];
		$this->siteCacheTags = [];
	}

	/**
	 * Extract unique parsed tokens from a string (supports both `{{...}}` and `<iikiti-token>`).
	 *
	 * @return list<array{token:string, namespace:string, key:string, format:?string}>
	 */
	public function extractTokens(string $text): array
	{
		$found = [];

		if (str_contains($text, '{{') && 0 < preg_match_all(self::TOKEN_PATTERN, $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) {
				$parsed = $this->parseTokenParts($match[1], $match[2] ?? null);
				if (null !== $parsed) {
					$found[$parsed['token']] = $parsed;
				}
			}
		}

		if (str_contains($text, '<iikiti-token')) {
			$doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body><div id="__dv_ext">'.$text.'</div></body></html>', \LIBXML_NOERROR);
			$root = $doc->getElementById('__dv_ext');
			if ($root instanceof \Dom\Element) {
				foreach ($root->getElementsByTagName('iikiti-token') as $el) {
					$parsed = $this->parseTokenElement($el);
					if (null !== $parsed) {
						$found[$parsed['token']] = $parsed;
					}
				}
			}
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
		$scanValue = function (mixed $value) use (&$scanValue, &$collected): void {
			if (is_string($value)) {
				if (str_contains($value, '{{') || str_contains($value, '<iikiti-token')) {
					foreach ($this->extractTokens($value) as $token) {
						$collected[$token['token']] = $token;
					}
				}

				return;
			}
			if (is_array($value)) {
				foreach ($value as $nested) {
					$scanValue($nested);
				}
			}
		};
		$walk = function (array $list) use (&$walk, $scanValue): void {
			foreach ($list as $node) {
				if (!is_array($node)) {
					continue;
				}
				if (is_array($node['content'] ?? null)) {
					$scanValue($node['content']);
				}
				if (is_array($node['props'] ?? null)) {
					$scanValue($node['props']);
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
	 * batched call per provider namespace, returning cache tags and propagating
	 * cacheability / max-age metadata into any supplied collectors.
	 *
	 * @param list<array<string, mixed>> $nodes
	 *
	 * @return list<string>
	 */
	public function warmForTree(
		array $nodes,
		?Site $site,
		?DynamicVariableContext $context = null,
		?RenderCacheTagCollector $renderCacheTags = null,
		?RequestCacheTagCollector $requestCacheTags = null,
	): array {
		$tokens = $this->extractTokensFromTree($nodes);
		if ([] === $tokens) {
			return [];
		}

		$ctx = $context ?? new DynamicVariableContext(site: $site);

		return $this->warmTokens($tokens, $ctx, $renderCacheTags, $requestCacheTags);
	}

	/**
	 * Warm an explicit list of parsed tokens under the given context and
	 * propagate cache tags, `maxAge`, and `markUncacheable()` into the supplied
	 * collectors (including for already-memoized partitions).
	 *
	 * @param list<array{token:string, namespace:string, key:string, format:?string}> $tokens
	 *
	 * @return list<string>
	 */
	public function warmTokensForContext(
		array $tokens,
		DynamicVariableContext $context,
		?RenderCacheTagCollector $renderCacheTags = null,
		?RequestCacheTagCollector $requestCacheTags = null,
	): array {
		if ([] === $tokens) {
			return [];
		}

		return $this->warmTokens($tokens, $context, $renderCacheTags, $requestCacheTags);
	}

	/**
	 * Resolve dynamic variable tokens in plain text or rich-text HTML.
	 */
	public function resolveText(
		string $text,
		?Site $site,
		bool $allowHtml = false,
		bool $editorMode = false,
		?DynamicVariableContext $context = null,
		?RenderCacheTagCollector $renderCacheTags = null,
		?RequestCacheTagCollector $requestCacheTags = null,
	): string {
		$hasBraces = str_contains($text, '{{');
		$hasTokenTag = str_contains($text, '<iikiti-token');
		if (!$hasBraces && !$hasTokenTag) {
			return $text;
		}

		$tokens = $this->extractTokens($text);
		if ([] === $tokens) {
			return $text;
		}

		$ctx = $context ?? new DynamicVariableContext(site: $site, editorMode: $editorMode);
		$partitionKey = $ctx->cachePartitionKey();
		$this->warmTokens($tokens, $ctx, $renderCacheTags, $requestCacheTags);

		$effectiveEditorMode = $editorMode || $ctx->editorMode;
		$preserveUser = $ctx->deliveryMode && $ctx->preserveUserTokens;

		if ($allowHtml && ($hasTokenTag || str_contains($text, '<'))) {
			return $this->resolveRichHtml($text, $partitionKey, $effectiveEditorMode, $preserveUser);
		}

		return $this->replaceTokensInString($text, $partitionKey, $allowHtml, $effectiveEditorMode, $preserveUser);
	}

	/**
	 * Resolve dynamic variable tokens inside an existing `\Dom\HTMLDocument`
	 * subtree (used by `DynamicTokenResponseFilter` in `OutputParser`).
	 *
	 * @param list<string> $skipTags
	 */
	public function resolveDomDocument(
		\Dom\HTMLDocument $doc,
		\Dom\Node $root,
		DynamicVariableContext $context,
		?RequestCacheTagCollector $requestCacheTags = null,
		array $skipTags = ['script', 'style', 'textarea', 'pre', 'code'],
	): void {
		$tokens = $this->extractTokensFromDom($root, $skipTags);
		if ([] === $tokens) {
			return;
		}

		$partitionKey = $context->cachePartitionKey();
		$this->warmTokens($tokens, $context, null, $requestCacheTags);
		$this->resolveDomSubtree(
			$doc,
			$root,
			$partitionKey,
			$context->editorMode,
			$context->deliveryMode && $context->preserveUserTokens,
			$skipTags,
			respectNoTokens: true,
		);
	}

	/**
	 * DOM-aware rich HTML token resolution: expands HTML-typed tokens and
	 * `<iikiti-token>` elements only inside text/element nodes (never inside
	 * attributes) and re-validates `href`/`src` attributes after plain-text
	 * token expansion to prevent `javascript:` URI injection and attribute breakout.
	 */
	private function resolveRichHtml(string $html, string $partitionKey, bool $editorMode, bool $preserveUser): string
	{
		$doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body><div id="__dv_rich_root">'.$html.'</div></body></html>', \LIBXML_NOERROR);
		$root = $doc->getElementById('__dv_rich_root');
		if (!$root instanceof \Dom\Element) {
			return $this->replaceTokensInString($html, $partitionKey, false, $editorMode, $preserveUser);
		}

		$this->resolveDomSubtree($doc, $root, $partitionKey, $editorMode, $preserveUser);

		return $root->innerHTML;
	}

	/**
	 * @param list<string> $skipTags
	 */
	private function resolveDomSubtree(
		\Dom\HTMLDocument $doc,
		\Dom\Node $parent,
		string $partitionKey,
		bool $editorMode,
		bool $preserveUser,
		array $skipTags = [],
		bool $respectNoTokens = false,
	): void {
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
				$this->replaceTokensInTextNode($doc, $parent, $child, $text, $partitionKey, $editorMode, $preserveUser);
				continue;
			}

			if ($child instanceof \Dom\Element) {
				$tag = strtolower($child->tagName);
				if (in_array($tag, $skipTags, true)) {
					continue;
				}
				if ($respectNoTokens && ($child->hasAttribute('data-no-tokens') || $child->hasAttribute('contenteditable'))) {
					continue;
				}

				if ('iikiti-token' === $tag) {
					$this->replaceTokenElement($doc, $parent, $child, $partitionKey, $editorMode, $preserveUser);
					continue;
				}

				$attrs = [];
				foreach ($child->attributes as $attr) {
					$attrs[] = $attr;
				}
				$urlAttrs = ['href', 'src', 'action', 'formaction', 'poster', 'data', 'xlink:href'];
				foreach ($attrs as $attr) {
					$val = $attr->value;
					if (!str_contains($val, '{{')) {
						continue;
					}
					$attrName = strtolower($attr->name);
					if (str_starts_with($attrName, 'on') || 'srcdoc' === $attrName) {
						continue;
					}
					// Never allow HTML-formatted tokens inside attributes (plain text only).
					$resolved = $this->replaceTokensInString($val, $partitionKey, false, $editorMode, $preserveUser);
					if (in_array($attrName, $urlAttrs, true)) {
						if ('' === trim($resolved) || !$this->isAllowedUrl(trim($resolved))) {
							$child->removeAttribute($attr->name);
							continue;
						}
					}
					$child->setAttribute($attr->name, $resolved);
				}

				$this->resolveDomSubtree($doc, $child, $partitionKey, $editorMode, $preserveUser, $skipTags, $respectNoTokens);
			}
		}
	}

	private function replaceTokenElement(
		\Dom\HTMLDocument $doc,
		\Dom\Node $parent,
		\Dom\Element $el,
		string $partitionKey,
		bool $editorMode,
		bool $preserveUser,
	): void {
		$parsed = $this->parseTokenElement($el);
		$fallback = $el->getAttribute('data-fallback') ?? '';

		if (null === $parsed) {
			if (!$editorMode) {
				$this->replaceNodeWithText($doc, $parent, $el, $fallback);
			}

			return;
		}

		$tokenBody = $parsed['token'];
		if ($preserveUser && 'user' === $parsed['namespace']) {
			return;
		}

		if (!array_key_exists($tokenBody, $this->resolvedValues[$partitionKey] ?? [])) {
			if (!$editorMode) {
				$this->replaceNodeWithText($doc, $parent, $el, $fallback);
			}

			return;
		}

		$resolved = $this->resolvedValues[$partitionKey][$tokenBody];
		if ('' === $resolved) {
			if (!$editorMode) {
				$this->replaceNodeWithText($doc, $parent, $el, $fallback);
			}

			return;
		}

		$isHtml = isset($this->htmlTokens[$partitionKey][$tokenBody]);
		if ($isHtml) {
			$safeHtml = $this->sanitizeAllowedHtml($resolved);
			if (str_contains($safeHtml, '<')) {
				$this->replaceNodeWithHtmlFragment($doc, $parent, $el, $safeHtml);

				return;
			}
			$this->replaceNodeWithText($doc, $parent, $el, html_entity_decode($safeHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

			return;
		}

		$this->replaceNodeWithText($doc, $parent, $el, $resolved);
	}

	private function replaceNodeWithText(\Dom\HTMLDocument $doc, \Dom\Node $parent, \Dom\Node $target, string $text): void
	{
		if ('' === $text) {
			$parent->removeChild($target);

			return;
		}
		// Always emit fallback / plain values as Text nodes so raw HTML is never injected.
		$parent->replaceChild($doc->createTextNode($text), $target);
	}

	/**
	 * Splits a `\Dom\Text` node around `self::TOKEN_PATTERN` matches so
	 * surrounding literal text (which `\Dom\HTMLDocument` has already entity-
	 * decoded) and plain-text tokens are ALWAYS emitted as `\Dom\Text` nodes
	 * and NEVER re-parsed as HTML (preventing entity-to-HTML XSS and `&amp;`
	 * corruption). Only individually verified HTML-typed tokens are parsed via
	 * `replaceNodeWithHtmlFragment()` after `sanitizeAllowedHtml()`.
	 */
	private function replaceTokensInTextNode(
		\Dom\HTMLDocument $doc,
		\Dom\Node $parent,
		\Dom\Text $target,
		string $text,
		string $partitionKey,
		bool $editorMode,
		bool $preserveUser,
	): void {
		$count = preg_match_all(self::TOKEN_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
		if (false === $count || 0 === $count) {
			return;
		}

		$offset = 0;
		foreach ($matches as $match) {
			$rawToken = $match[0][0];
			$matchPos = $match[0][1];
			if ($matchPos > $offset) {
				$parent->insertBefore($doc->createTextNode(substr($text, $offset, $matchPos - $offset)), $target);
			}
			$offset = $matchPos + strlen($rawToken);

			$fullKey = $match[1][0];
			$format = $match[2][0] ?? null;
			$parsed = $this->parseTokenParts($fullKey, $format);
			if (null === $parsed) {
				if ($editorMode) {
					$parent->insertBefore($doc->createTextNode($rawToken), $target);
				}
				continue;
			}

			if ($preserveUser && 'user' === $parsed['namespace']) {
				$parent->insertBefore($doc->createTextNode($rawToken), $target);
				continue;
			}

			$tokenBody = $parsed['token'];
			if (!array_key_exists($tokenBody, $this->resolvedValues[$partitionKey] ?? [])) {
				if ($editorMode) {
					$parent->insertBefore($doc->createTextNode($rawToken), $target);
				}
				continue;
			}

			$resolved = $this->resolvedValues[$partitionKey][$tokenBody];
			$isHtml = isset($this->htmlTokens[$partitionKey][$tokenBody]);
			if ($isHtml) {
				$safeHtml = $this->sanitizeAllowedHtml($resolved);
				if (str_contains($safeHtml, '<')) {
					$this->insertHtmlFragmentBefore($doc, $parent, $target, $safeHtml);
				} elseif ('' !== $safeHtml) {
					$parent->insertBefore($doc->createTextNode(html_entity_decode($safeHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $target);
				}
				continue;
			}

			$parent->insertBefore($doc->createTextNode($resolved), $target);
		}

		if ($offset < strlen($text)) {
			$parent->insertBefore($doc->createTextNode(substr($text, $offset)), $target);
		}

		$parent->removeChild($target);
	}

	private function insertHtmlFragmentBefore(\Dom\HTMLDocument $doc, \Dom\Node $parent, \Dom\Node $before, string $html): void
	{
		$fragDoc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body><div id="__dv_frag">'.$html.'</div></body></html>', \LIBXML_NOERROR);
		$fragRoot = $fragDoc->getElementById('__dv_frag');
		if ($fragRoot instanceof \Dom\Element) {
			foreach ($fragRoot->childNodes as $fragChild) {
				$parent->insertBefore($doc->importNode($fragChild, true), $before);
			}
		}
	}

	private function replaceNodeWithHtmlFragment(\Dom\HTMLDocument $doc, \Dom\Node $parent, \Dom\Node $target, string $html): void
	{
		$this->insertHtmlFragmentBefore($doc, $parent, $target, $html);
		$parent->removeChild($target);
	}

	private function replaceTokensInString(string $text, string $partitionKey, bool $allowHtml, bool $editorMode, bool $preserveUser): string
	{
		return (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			function (array $match) use ($partitionKey, $allowHtml, $editorMode, $preserveUser): string {
				$fullKey = $match[1];
				$format = $match[2] ?? null;
				$parsed = $this->parseTokenParts($fullKey, $format);
				if (null === $parsed) {
					return $editorMode ? $match[0] : '';
				}

				if ($preserveUser && 'user' === $parsed['namespace']) {
					return $match[0];
				}

				$tokenBody = $parsed['token'];
				if (!array_key_exists($tokenBody, $this->resolvedValues[$partitionKey] ?? [])) {
					return $editorMode ? $match[0] : '';
				}

				$resolved = $this->resolvedValues[$partitionKey][$tokenBody];
				$isHtml = isset($this->htmlTokens[$partitionKey][$tokenBody]);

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
	public function resolveUrl(
		string $value,
		?Site $site,
		?DynamicVariableContext $context = null,
		?RenderCacheTagCollector $renderCacheTags = null,
		?RequestCacheTagCollector $requestCacheTags = null,
	): string {
		if (!str_contains($value, '{{')) {
			return $value;
		}

		$resolved = trim($this->resolveText($value, $site, allowHtml: false, editorMode: false, context: $context, renderCacheTags: $renderCacheTags, requestCacheTags: $requestCacheTags));
		if ('' === $resolved) {
			return '';
		}

		if (null !== $context && $context->deliveryMode && $context->preserveUserTokens && str_contains($resolved, '{{user.')) {
			// Probe the URL with user tokens substituted to a safe literal so
			// `javascript:{{user.username}}` and `data:...,{{user.name}}` are rejected.
			$probe = (string) preg_replace(self::TOKEN_PATTERN, 'placeholder', $resolved);

			return $this->isAllowedUrl($probe) ? $resolved : '';
		}

		return $this->isAllowedUrl($resolved) ? $resolved : '';
	}

	/**
	 * @param list<array{token:string, namespace:string, key:string, format:?string}> $tokens
	 *
	 * @return list<string>
	 */
	private function warmTokens(
		array $tokens,
		DynamicVariableContext $context,
		?RenderCacheTagCollector $renderCacheTags = null,
		?RequestCacheTagCollector $requestCacheTags = null,
	): array {
		$run = function () use ($tokens, $context, $renderCacheTags, $requestCacheTags): array {
			$partitionKey = $context->cachePartitionKey();
			if (!isset($this->cacheMeta[$partitionKey])) {
				$this->cacheMeta[$partitionKey] = [
					'cacheTags' => [],
					'cacheable' => true,
					'uncacheableReasons' => [],
					'maxAge' => null,
				];
			}

			$preserveUser = $context->deliveryMode && $context->preserveUserTokens;
			$byNamespace = [];
			foreach ($tokens as $token) {
				if ($preserveUser && 'user' === $token['namespace']) {
					continue;
				}
				if (array_key_exists($token['token'], $this->resolvedValues[$partitionKey] ?? [])) {
					continue;
				}
				$byNamespace[$token['namespace']][] = [
					'token' => $token['token'],
					'key' => $token['key'],
					'format' => $token['format'],
				];
			}

			foreach ($byNamespace as $namespace => $requests) {
				$provider = $this->registry->getProvider($namespace);
				if (null === $provider) {
					continue;
				}
				try {
					if ($provider instanceof ContextAwareDynamicVariableProviderInterface) {
						$result = $provider->resolveBatchWithContext($requests, $context);
					} else {
						// Site-scoped providers (e.g. `business.*`) are memoized per site
						// so query-block loops do not re-query once per row.
						$siteKey = null !== $context->site && null !== $context->site->getId() ? (int) $context->site->getId() : 0;
						$missing = [];
						foreach ($requests as $req) {
							if (array_key_exists($req['token'], $this->siteResolvedValues[$siteKey] ?? [])) {
								$this->resolvedValues[$partitionKey][$req['token']] = $this->siteResolvedValues[$siteKey][$req['token']];
								if (isset($this->siteHtmlTokens[$siteKey][$req['token']])) {
									$this->htmlTokens[$partitionKey][$req['token']] = true;
								}
							} else {
								$missing[] = $req;
							}
						}
						foreach ($this->siteCacheTags[$siteKey] ?? [] as $tag) {
							$this->cacheMeta[$partitionKey]['cacheTags'][$tag] = true;
						}
						if ([] === $missing) {
							continue;
						}
						$result = $provider->resolveBatch($missing, $context->site);
						foreach ($result->values as $tokenBody => $resolvedValue) {
							$this->siteResolvedValues[$siteKey][$tokenBody] = $resolvedValue;
							$this->resolvedValues[$partitionKey][$tokenBody] = $resolvedValue;
						}
						foreach (array_keys($result->htmlTokens) as $tokenBody) {
							$this->siteHtmlTokens[$siteKey][$tokenBody] = true;
							$this->htmlTokens[$partitionKey][$tokenBody] = true;
						}
						foreach ($result->cacheTags as $tag) {
							$this->siteCacheTags[$siteKey][] = $tag;
							$this->cacheMeta[$partitionKey]['cacheTags'][$tag] = true;
						}
						if (isset($this->siteCacheTags[$siteKey])) {
							$this->siteCacheTags[$siteKey] = array_values(array_unique($this->siteCacheTags[$siteKey]));
						}
						if (!$result->cacheable) {
							$this->cacheMeta[$partitionKey]['cacheable'] = false;
							$reason = trim($result->uncacheableReason ?? 'dynamic_var_uncacheable');
							if ('' !== $reason) {
								$this->cacheMeta[$partitionKey]['uncacheableReasons'][$reason] = true;
							}
						}
						if (null !== $result->maxAge && $result->maxAge > 0) {
							$existing = $this->cacheMeta[$partitionKey]['maxAge'];
							$this->cacheMeta[$partitionKey]['maxAge'] = null === $existing ? $result->maxAge : min($existing, $result->maxAge);
						}
						continue;
					}

					foreach ($result->values as $tokenBody => $resolvedValue) {
						$this->resolvedValues[$partitionKey][$tokenBody] = $resolvedValue;
					}
					foreach (array_keys($result->htmlTokens) as $tokenBody) {
						$this->htmlTokens[$partitionKey][$tokenBody] = true;
					}
					foreach ($result->cacheTags as $tag) {
						$this->cacheMeta[$partitionKey]['cacheTags'][$tag] = true;
					}
					if (!$result->cacheable) {
						$this->cacheMeta[$partitionKey]['cacheable'] = false;
						$reason = trim($result->uncacheableReason ?? 'dynamic_var_uncacheable');
						if ('' !== $reason) {
							$this->cacheMeta[$partitionKey]['uncacheableReasons'][$reason] = true;
						}
					}
					if (null !== $result->maxAge && $result->maxAge > 0) {
						$existing = $this->cacheMeta[$partitionKey]['maxAge'];
						$this->cacheMeta[$partitionKey]['maxAge'] = null === $existing ? $result->maxAge : min($existing, $result->maxAge);
					}
				} catch (\Throwable) {
					// Fail-safe: a throwing provider must not break page rendering.
				}
			}

			$meta = $this->cacheMeta[$partitionKey];
			$tags = array_keys($meta['cacheTags']);

			if (null !== $renderCacheTags) {
				foreach ($tags as $tag) {
					$renderCacheTags->add($tag);
				}
				if (!$meta['cacheable']) {
					foreach (array_keys($meta['uncacheableReasons']) as $reason) {
						$renderCacheTags->markUncacheable($reason);
					}
				}
				if (null !== $meta['maxAge']) {
					$renderCacheTags->capMaxAge($meta['maxAge']);
				}
			}

			if (null !== $requestCacheTags) {
				foreach ($tags as $tag) {
					$requestCacheTags->add($tag);
				}
				if (!$meta['cacheable']) {
					foreach (array_keys($meta['uncacheableReasons']) as $reason) {
						$requestCacheTags->markUncacheable($reason);
					}
				}
				if (null !== $meta['maxAge']) {
					$requestCacheTags->capMaxAge($meta['maxAge']);
				}
			}

			return $tags;
		};

		if (null !== $this->timer) {
			return $this->timer->measure('iikiti.dynamic_var.warm', $run, 'iikiti.render');
		}

		return $run();
	}

	/**
	 * @param list<string> $skipTags
	 *
	 * @return list<array{token:string, namespace:string, key:string, format:?string}>
	 */
	private function extractTokensFromDom(\Dom\Node $parent, array $skipTags): array
	{
		$found = [];
		$walk = function (\Dom\Node $node) use (&$walk, &$found, $skipTags): void {
			foreach ($node->childNodes as $child) {
				if ($child instanceof \Dom\Text) {
					$val = $child->nodeValue ?? '';
					if (str_contains($val, '{{') && 0 < preg_match_all(self::TOKEN_PATTERN, $val, $matches, PREG_SET_ORDER)) {
						foreach ($matches as $match) {
							$parsed = $this->parseTokenParts($match[1], $match[2] ?? null);
							if (null !== $parsed) {
								$found[$parsed['token']] = $parsed;
							}
						}
					}
					continue;
				}
				if ($child instanceof \Dom\Element) {
					$tag = strtolower($child->tagName);
					if (in_array($tag, $skipTags, true) || $child->hasAttribute('data-no-tokens') || $child->hasAttribute('contenteditable')) {
						continue;
					}
					if ('iikiti-token' === $tag) {
						$parsed = $this->parseTokenElement($child);
						if (null !== $parsed) {
							$found[$parsed['token']] = $parsed;
						}
						continue;
					}
					foreach ($child->attributes as $attr) {
						$val = $attr->value;
						if (str_contains($val, '{{') && 0 < preg_match_all(self::TOKEN_PATTERN, $val, $matches, PREG_SET_ORDER)) {
							foreach ($matches as $match) {
								$parsed = $this->parseTokenParts($match[1], $match[2] ?? null);
								if (null !== $parsed) {
									$found[$parsed['token']] = $parsed;
								}
							}
						}
					}
					$walk($child);
				}
			}
		};

		$walk($parent);

		return array_values($found);
	}

	/**
	 * @return ?array{token:string, namespace:string, key:string, format:?string}
	 */
	private function parseTokenElement(\Dom\Element $el): ?array
	{
		$fullKey = trim($el->getAttribute('data-token') ?? '');
		if ('' === $fullKey || 1 !== preg_match(self::TOKEN_BODY_PATTERN, $fullKey)) {
			return null;
		}
		$rawFormat = trim($el->getAttribute('data-format') ?? '');
		$format = '' !== $rawFormat ? $rawFormat : null;
		if (null !== $format && 1 !== preg_match(self::FORMAT_PATTERN, $format)) {
			$format = null;
		}

		return $this->parseTokenParts($fullKey, $format);
	}

	/**
	 * @return ?array{token:string, namespace:string, key:string, format:?string}
	 */
	private function parseTokenParts(string $fullKey, ?string $format): ?array
	{
		$dotPos = strpos($fullKey, '.');
		if (false === $dotPos || $dotPos < 1 || $dotPos >= strlen($fullKey) - 1) {
			return null;
		}
		$namespace = substr($fullKey, 0, $dotPos);
		$key = substr($fullKey, $dotPos + 1);
		$tokenBody = null !== $format ? $fullKey.'|'.$format : $fullKey;

		return [
			'token' => $tokenBody,
			'namespace' => $namespace,
			'key' => $key,
			'format' => $format,
		];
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

		// Use the HTML5 parser to match RichTextSanitizer and avoid HTML4/HTML5 mXSS differentials.
		$doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="__dv_root">'.$html.'</div></body></html>', \LIBXML_NOERROR);
		$root = $doc->getElementById('__dv_root');
		if (!$root instanceof \Dom\Element) {
			return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}

		$this->sanitizeDomChildren($root);

		$output = '';
		foreach ($root->childNodes as $child) {
			$output .= $doc->saveHtml($child);
		}

		return $output;
	}

	private function sanitizeDomChildren(\Dom\Node $parent): void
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
			if (!in_array($tag, self::ALLOWED_HTML_TAGS, true)) {
				// Unwrap disallowed tags (drop script/style content completely).
				if (in_array($tag, self::DROP_SUBTREE_TAGS, true)) {
					$parent->removeChild($child);
					continue;
				}
				$this->sanitizeDomChildren($child);
				while ($child->firstChild instanceof \Dom\Node) {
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
				$name = strtolower($attr->name);
				if (!in_array($name, self::ALLOWED_HTML_ATTRIBUTES, true)) {
					$child->removeAttribute($attr->name);
					continue;
				}
				if ('href' === $name && !$this->isAllowedUrl(trim($attr->value))) {
					$child->removeAttribute($attr->name);
				}
			}

			$this->sanitizeDomChildren($child);
		}
	}
}
