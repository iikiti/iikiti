<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Converts nonce-based CSP headers on edge-cacheable HTML responses into
 * equivalent sha256 hash-based CSP without injecting per-request nonces.
 *
 * Uses PHP 8.5's spec-compliant HTML5 DOM parser (\Dom\HTMLDocument) so
 * comments, <textarea>, and attribute values cannot cause parsing differentials.
 * Fails closed (returns false) on inline event handlers, inline style attributes,
 * unlisted cross-origin scripts/stylesheets, or header size cap overflow.
 */
final readonly class CspHashModeProcessor
{
	public const int MAX_CSP_HEADER_BYTES = 4096;

	private const array JS_SCRIPT_TYPES = [
		'',
		'text/javascript',
		'application/javascript',
		'application/ecmascript',
		'text/ecmascript',
		'module',
	];

	public function apply(Response $response, string $nonce): bool
	{
		$html = $response->getContent();
		if (!is_string($html) || '' === $html) {
			return true;
		}

		try {
			$doc = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
		} catch (\Throwable) {
			return false;
		}

		$scriptHashes = [];
		$styleHashes = [];
		$externalScriptOrigins = [];
		$externalStyleOrigins = [];

		$removedNonce = false;
		foreach ($doc->getElementsByTagName('*') as $element) {
			foreach ($element->attributes as $attr) {
				$attrName = strtolower($attr->localName);
				if ('style' === $attrName || str_starts_with($attrName, 'on')) {
					return false;
				}
			}

			$tag = strtolower($element->localName);
			if (('script' === $tag || 'style' === $tag) && $element->hasAttribute('nonce')) {
				$element->removeAttribute('nonce');
				$removedNonce = true;
			}
			if ('script' === $tag) {
				$src = $element->getAttribute('src');
				if (null !== $src && '' !== trim($src)) {
					$origin = self::extractCrossOriginHost($src);
					if (null !== $origin) {
						$externalScriptOrigins[$origin] = true;
					}
					continue;
				}
				$type = strtolower(trim((string) $element->getAttribute('type')));
				if (!in_array($type, self::JS_SCRIPT_TYPES, true)) {
					continue;
				}
				$body = $element->textContent;
				if (is_string($body) && '' !== $body) {
					$hash = "'sha256-".base64_encode(hash('sha256', $body, true))."'";
					$scriptHashes[$hash] = true;
				}
			} elseif ('style' === $tag) {
				$body = $element->textContent;
				if (is_string($body) && '' !== $body) {
					$hash = "'sha256-".base64_encode(hash('sha256', $body, true))."'";
					$styleHashes[$hash] = true;
				}
			} elseif ('link' === $tag) {
				$rel = strtolower((string) $element->getAttribute('rel'));
				$href = $element->getAttribute('href');
				if (str_contains($rel, 'stylesheet') && null !== $href && '' !== trim($href)) {
					$origin = self::extractCrossOriginHost($href);
					if (null !== $origin) {
						$externalStyleOrigins[$origin] = true;
					}
				}
			}
		}

		$nonceToken = sprintf("'nonce-%s'", $nonce);
		$rewrittenHeaders = [];

		foreach (['Content-Security-Policy', 'Content-Security-Policy-Report-Only'] as $headerName) {
			$policy = $response->headers->get($headerName);
			if (!is_string($policy) || '' === $policy || !str_contains($policy, $nonceToken)) {
				continue;
			}

			$rewritten = $this->rewritePolicy(
				$policy,
				$nonceToken,
				array_keys($scriptHashes),
				array_keys($styleHashes),
				array_keys($externalScriptOrigins),
				array_keys($externalStyleOrigins),
			);
			if (null === $rewritten || strlen($rewritten) > self::MAX_CSP_HEADER_BYTES) {
				return false;
			}
			$rewrittenHeaders[$headerName] = $rewritten;
		}

		foreach ($rewrittenHeaders as $headerName => $value) {
			$response->headers->set($headerName, $value);
		}
		if ($removedNonce && [] !== $rewrittenHeaders) {
			$response->setContent($doc->saveHtml());
		}

		return true;
	}

	/**
	 * @param list<string> $scriptHashes
	 * @param list<string> $styleHashes
	 * @param list<string> $externalScriptOrigins
	 * @param list<string> $externalStyleOrigins
	 */
	private function rewritePolicy(
		string $policy,
		string $nonceToken,
		array $scriptHashes,
		array $styleHashes,
		array $externalScriptOrigins,
		array $externalStyleOrigins,
	): ?string {
		$directives = array_filter(array_map('trim', explode(';', $policy)), static fn (string $d): bool => '' !== $d);
		$updated = [];

		foreach ($directives as $directive) {
			$tokens = preg_split('/\s+/', $directive);
			if (!is_array($tokens)) {
				continue;
			}
			$name = strtolower($tokens[0]);
			$sources = array_slice($tokens, 1);

			if ('script-src' === $name && !self::allowsExternalOrigins($sources, $externalScriptOrigins)) {
				return null;
			}
			if ('style-src' === $name && !self::allowsExternalOrigins($sources, $externalStyleOrigins)) {
				return null;
			}

			$newSources = [];
			foreach ($sources as $token) {
				if ($token === $nonceToken) {
					$hashes = 'script-src' === $name ? $scriptHashes : ('style-src' === $name ? $styleHashes : []);
					foreach ($hashes as $hash) {
						$newSources[] = $hash;
					}
					continue;
				}
				$newSources[] = $token;
			}

			if ([] === $newSources) {
				$newSources[] = "'none'";
			}

			$updated[] = $tokens[0].' '.implode(' ', $newSources);
		}

		return implode('; ', $updated);
	}

	private static function extractCrossOriginHost(string $url): ?string
	{
		$trimmed = trim($url);
		if ('' === $trimmed || (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//'))) {
			return null;
		}

		return UriHelper::extractOrigin($trimmed, ['http', 'https'], allowProtocolRelative: true);
	}

	/**
	 * @param list<string> $sources
	 * @param list<string> $origins
	 */
	private static function allowsExternalOrigins(array $sources, array $origins): bool
	{
		if ([] === $origins) {
			return true;
		}
		$normalizedSources = array_map(static fn (string $s): string => rtrim(strtolower($s), '/'), $sources);
		foreach ($origins as $origin) {
			if (!in_array(strtolower($origin), $normalizedSources, true)) {
				return false;
			}
		}

		return true;
	}
}
