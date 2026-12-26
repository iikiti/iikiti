<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\ConsentDrift;

use iikiti\CMS\Consent\ConsentBaselineSnapshot;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftIssue;
use iikiti\Extension\ContentHealth\Service\InternalLinkChecker;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Peast\Peast;
use Peast\Syntax\Node\AssignmentExpression;
use Peast\Syntax\Node\CallExpression;
use Peast\Syntax\Node\Identifier;
use Peast\Syntax\Node\MemberExpression;
use Peast\Syntax\Node\StringLiteral;
use Peast\Traverser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Built-in PHP rendered-page scanner inspecting HTTP `Set-Cookie` headers,
 * rendered HTML DOM tags/CSS external origins, and inline `<script>` ASTs via
 * `mck89/peast` inside isolated anonymous `SUB_REQUEST`s.
 */
final readonly class LivePageConsentDriftScanner
{
	public const REQUEST_ATTRIBUTE = '_iikiti_consent_drift_scan';
	public const MAX_INLINE_SCRIPT_BYTES = 131_072;

	public function __construct(
		private HttpKernelInterface $httpKernel,
		private TokenStorageInterface $tokenStorage,
		private InternalLinkChecker $internalLinkChecker,
		private ?PublishedContentContext $publishedContentContext = null,
		private ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * @return array{
	 *     pagesScanned: int,
	 *     scannedPaths: list<string>,
	 *     findings: list<array{
	 *         findingType: string,
	 *         identifier: string,
	 *         origin: ?string,
	 *         path: string,
	 *         signal: string
	 *     }>
	 * }
	 */
	public function scanSite(Site $site, ConsentBaselineSnapshot $baseline, int $maxPages = 100): array
	{
		$siteId = (int) ($site->getId() ?? 0);
		$paths = $this->resolveTargetPaths($siteId, $maxPages);
		$siteHost = $this->resolvePrimaryHost($site);

		$pagesScanned = 0;
		$scannedPaths = [];
		$findings = [];

		SiteRegistry::pushSite($site);
		try {
			$run = function () use (
				$paths,
				$siteHost,
				$baseline,
				&$pagesScanned,
				&$scannedPaths,
				&$findings,
			): void {
				foreach ($paths as $path) {
					$pageFindings = null !== $this->profilerTimer ?
						$this->profilerTimer->measure(
							'iikiti.content_health.drift_scan_page',
							fn (): ?array => $this->scanSinglePage($path, $siteHost, $baseline),
							'content_health',
						) :
						$this->scanSinglePage($path, $siteHost, $baseline);

					if (null === $pageFindings) {
						continue;
					}

					++$pagesScanned;
					$scannedPaths[] = $path;
					foreach ($pageFindings as $finding) {
						$findings[] = $finding;
					}
				}
			};
			if (null !== $this->publishedContentContext) {
				$this->publishedContentContext->runLiveOnly($run);
			} else {
				$run();
			}
		} finally {
			SiteRegistry::popSite();
		}

		return [
			'pagesScanned' => $pagesScanned,
			'scannedPaths' => $scannedPaths,
			'findings' => $findings,
		];
	}

	/**
	 * Scans a rendered HTML body and response `Set-Cookie` headers directly
	 * (public for unit testing without kernel boot).
	 *
	 * @param list<string> $setCookieHeaders
	 *
	 * @return list<array{
	 *     findingType: string,
	 *     identifier: string,
	 *     origin: ?string,
	 *     path: string,
	 *     signal: string
	 * }>
	 */
	public function inspectResponse(
		string $path,
		string $siteHost,
		array $setCookieHeaders,
		string $html,
		ConsentBaselineSnapshot $baseline,
	): array {
		$findings = [];

		// 1. HTTP Set-Cookie headers
		foreach ($setCookieHeaders as $header) {
			$namePart = trim(explode(';', $header, 2)[0]);
			$cookieName = trim(explode('=', $namePart, 2)[0]);
			if ('' === $cookieName || $baseline->matchesCookie($cookieName)) {
				continue;
			}
			$findings[] = [
				'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_COOKIE,
				'identifier' => $cookieName,
				'origin' => null,
				'path' => $path,
				'signal' => 'set_cookie_header',
			];
		}

		if ('' === trim($html)) {
			return $findings;
		}

		// 2. Rendered DOM tags & CSS external origins
		$dom = IndexedHtmlDocument::fromDocument(\Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR));
		$this->inspectDom($dom, $path, $siteHost, $baseline, $findings);

		// 3. Inline <script> AST via mck89/peast
		foreach ($dom->querySelectorAll('script') as $scriptNode) {
			$src = trim((string) $scriptNode->getAttribute('src'));
			if ('' !== $src) {
				continue;
			}
			$code = $scriptNode->textContent ?? '';
			if ('' === trim($code) || strlen($code) > self::MAX_INLINE_SCRIPT_BYTES) {
				continue;
			}
			$this->inspectInlineScript($code, $path, $siteHost, $baseline, $findings);
		}

		return $findings;
	}

	/**
	 * @return list<array{
	 *     findingType: string,
	 *     identifier: string,
	 *     origin: ?string,
	 *     path: string,
	 *     signal: string
	 * }>|null
	 */
	private function scanSinglePage(string $path, string $siteHost, ConsentBaselineSnapshot $baseline): ?array
	{
		$normalizedPath = str_starts_with($path, '/') ? $path : '/'.$path;
		$subRequest = Request::create(
			'https://'.$siteHost.$normalizedPath,
			'GET',
			[],
			[],
			[],
			[
				'HTTP_HOST' => $siteHost,
				'HTTPS' => 'on',
				'HTTP_USER_AGENT' => 'iikiti-consent-drift-scanner/1.0',
			],
		);
		$subRequest->attributes->set(self::REQUEST_ATTRIBUTE, true);

		// Save/clear/restore TokenStorage so admin sub-requests never inherit an authenticated session.
		$savedToken = $this->tokenStorage->getToken();
		$this->tokenStorage->setToken(null);
		try {
			$response = $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST, true);
		} catch (\Throwable) {
			return null;
		} finally {
			$this->tokenStorage->setToken($savedToken);
		}

		if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
			return null;
		}

		$contentType = strtolower($response->headers->get('Content-Type', ''));
		if ('' !== $contentType && !str_contains($contentType, 'text/html')) {
			return null;
		}

		$setCookiesByName = [];
		foreach ($response->headers->getCookies() as $cookie) {
			$name = $cookie->getName();
			if ('' !== $name) {
				$setCookiesByName[strtolower($name)] = $name.'=REDACTED';
			}
		}
		foreach ($response->headers->all('set-cookie') as $rawCookie) {
			if (is_string($rawCookie) && '' !== $rawCookie) {
				$name = trim(explode('=', explode(';', $rawCookie, 2)[0], 2)[0]);
				if ('' !== $name && !isset($setCookiesByName[strtolower($name)])) {
					$setCookiesByName[strtolower($name)] = $rawCookie;
				}
			}
		}

		return $this->inspectResponse(
			$normalizedPath,
			$siteHost,
			array_values($setCookiesByName),
			(string) $response->getContent(),
			$baseline,
		);
	}

	/**
	 * @param list<array{findingType: string, identifier: string, origin: ?string, path: string, signal: string}> $findings
	 */
	private function inspectDom(
		IndexedHtmlDocument $dom,
		string $path,
		string $siteHost,
		ConsentBaselineSnapshot $baseline,
		array &$findings,
		int $depth = 0,
	): void {
		if ($depth > 5) {
			return;
		}
		$checks = [
			['script[src]', 'src', ContentHealthConsentDriftIssue::TYPE_UNDECLARED_SCRIPT_ORIGIN, true],
			['iframe[src]', 'src', ContentHealthConsentDriftIssue::TYPE_UNDECLARED_EMBED_ORIGIN, false],
			['embed[src]', 'src', ContentHealthConsentDriftIssue::TYPE_UNDECLARED_EMBED_ORIGIN, false],
			['object[data]', 'data', ContentHealthConsentDriftIssue::TYPE_UNDECLARED_EMBED_ORIGIN, false],
			['link[href]', 'href', ContentHealthConsentDriftIssue::TYPE_UNDECLARED_CONNECT_ORIGIN, false],
			['img[src]', 'src', ContentHealthConsentDriftIssue::TYPE_UNDECLARED_CONNECT_ORIGIN, false],
		];

		foreach ($checks as [$selector, $attr, $type, $isScript]) {
			foreach ($dom->querySelectorAll($selector) as $node) {
				if ('link[href]' === $selector) {
					$rel = strtolower((string) $node->getAttribute('rel'));
					if (1 !== preg_match('/\b(preconnect|dns-prefetch|preload|stylesheet|modulepreload)\b/', $rel)) {
						continue;
					}
				}
				$rawUrl = trim((string) $node->getAttribute($attr));
				$origin = $this->extractExternalOrigin($rawUrl, $siteHost);
				if (null === $origin) {
					continue;
				}
				$matched = $isScript ?
					$baseline->matchesScriptUrl($rawUrl) :
					$baseline->matchesEmbedUrl($rawUrl);
				if ($matched || $baseline->matchesOrigin($origin)) {
					continue;
				}
				$findings[] = [
					'findingType' => $type,
					'identifier' => $origin,
					'origin' => $origin,
					'path' => $path,
					'signal' => 'live_dom',
				];
			}
		}

		// Inspect <style> blocks for external @import or url(...) references.
		foreach ($dom->querySelectorAll('style') as $styleNode) {
			$css = $styleNode->textContent ?? '';
			if ('' === $css) {
				continue;
			}
			$matchedCount = preg_match_all('/(?:@import\s+(?:url\()?["\']?|url\(["\']?)(https?:\/\/[^"\')\s]+)/i', $css, $matches);
			if (is_int($matchedCount) && $matchedCount > 0) {
				foreach ($matches[1] as $rawUrl) {
					$origin = $this->extractExternalOrigin($rawUrl, $siteHost);
					if (null === $origin || $baseline->matchesOrigin($origin)) {
						continue;
					}
					$findings[] = [
						'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_CONNECT_ORIGIN,
						'identifier' => $origin,
						'origin' => $origin,
						'path' => $path,
						'signal' => 'live_dom',
					];
				}
			}
		}

		// Recurse into <template> contents (capped at depth 5).
		if ($depth < 5) {
			foreach ($dom->querySelectorAll('template') as $templateNode) {
				$inner = $templateNode->innerHTML;
				if ('' !== trim($inner)) {
					$this->inspectDom(
						IndexedHtmlDocument::fromDocument(\Dom\HTMLDocument::createFromString($inner, \LIBXML_NOERROR)),
						$path,
						$siteHost,
						$baseline,
						$findings,
						$depth + 1,
					);
				}
			}
		}
	}

	/**
	 * @param list<array{findingType: string, identifier: string, origin: ?string, path: string, signal: string}> $findings
	 */
	private function inspectInlineScript(
		string $code,
		string $path,
		string $siteHost,
		ConsentBaselineSnapshot $baseline,
		array &$findings,
	): void {
		// Quick literal scan for known dynamic tracker loader URLs even if AST parse fails.
		$urlMatched = preg_match_all('#https?://[a-zA-Z0-9.\-:]+\.[a-zA-Z]{2,}[^\s"\'`)]*#', $code, $urlMatches);
		if (is_int($urlMatched) && $urlMatched > 0) {
			foreach ($urlMatches[0] as $rawUrl) {
				if (1 !== preg_match('/(googletagmanager\.com|google-analytics\.com|connect\.facebook\.net|snap\.licdn\.com|analytics\.tiktok\.com|hotjar\.com|clarity\.ms|bat\.bing\.com)/i', $rawUrl)) {
					continue;
				}
				$origin = $this->extractExternalOrigin($rawUrl, $siteHost);
				if (null === $origin || $baseline->matchesScriptUrl($rawUrl) || $baseline->matchesOrigin($origin)) {
					continue;
				}
				$findings[] = [
					'findingType' => ContentHealthConsentDriftIssue::TYPE_INLINE_TRACKER_LOADER,
					'identifier' => $origin,
					'origin' => $origin,
					'path' => $path,
					'signal' => 'inline_js_ast',
				];
			}
		}

		try {
			$ast = Peast::latest($code)->parse();
		} catch (\Throwable) {
			return;
		}

		$traverser = new Traverser();
		$traverser->addFunction(function ($node) use ($path, $siteHost, $baseline, &$findings): void {
			// document.cookie = "name=..."
			if ($node instanceof AssignmentExpression) {
				$left = $node->getLeft();
				if ($left instanceof MemberExpression) {
					$obj = $left->getObject();
					$prop = $left->getProperty();
					if ($obj instanceof Identifier && 'document' === $obj->getName() && $prop instanceof Identifier && 'cookie' === $prop->getName()) {
						$right = $node->getRight();
						$cookieName = null;
						if ($right instanceof StringLiteral) {
							$cookieName = trim(explode('=', $right->getValue(), 2)[0]);
						}
						if (null !== $cookieName && '' !== $cookieName && !$baseline->matchesCookie($cookieName)) {
							$findings[] = [
								'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_COOKIE,
								'identifier' => $cookieName,
								'origin' => null,
								'path' => $path,
								'signal' => 'inline_js_ast',
							];
						}
					} elseif ($obj instanceof Identifier && in_array($obj->getName(), ['localStorage', 'sessionStorage'], true) && $prop instanceof StringLiteral) {
						$storage = $obj->getName();
						$key = trim($prop->getValue());
						if ('' !== $key && !$baseline->matchesStorageKey($storage, $key)) {
							$findings[] = [
								'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_STORAGE_KEY,
								'identifier' => $storage.':'.$key,
								'origin' => null,
								'path' => $path,
								'signal' => 'inline_js_ast',
							];
						}
					}
				}
			}

			// localStorage.setItem('k', ...) / sessionStorage.setItem('k', ...) / fetch('https://...') / navigator.sendBeacon('https://...')
			if ($node instanceof CallExpression) {
				$callee = $node->getCallee();
				$args = $node->getArguments();
				if ($callee instanceof MemberExpression) {
					$obj = $callee->getObject();
					$prop = $callee->getProperty();
					if ($obj instanceof Identifier && in_array($obj->getName(), ['localStorage', 'sessionStorage'], true) && $prop instanceof Identifier && 'setItem' === $prop->getName()) {
						$firstArg = $args[0] ?? null;
						if ($firstArg instanceof StringLiteral) {
							$storage = $obj->getName();
							$key = trim($firstArg->getValue());
							if ('' !== $key && !$baseline->matchesStorageKey($storage, $key)) {
								$findings[] = [
									'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_STORAGE_KEY,
									'identifier' => $storage.':'.$key,
									'origin' => null,
									'path' => $path,
									'signal' => 'inline_js_ast',
								];
							}
						}
					} elseif ($obj instanceof Identifier && 'navigator' === $obj->getName() && $prop instanceof Identifier && 'sendBeacon' === $prop->getName()) {
						$firstArg = $args[0] ?? null;
						if ($firstArg instanceof StringLiteral) {
							$origin = $this->extractExternalOrigin($firstArg->getValue(), $siteHost);
							if (null !== $origin && !$baseline->matchesOrigin($origin)) {
								$findings[] = [
									'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_CONNECT_ORIGIN,
									'identifier' => $origin,
									'origin' => $origin,
									'path' => $path,
									'signal' => 'inline_js_ast',
								];
							}
						}
					}
				} elseif ($callee instanceof Identifier && 'fetch' === $callee->getName()) {
					$firstArg = $args[0] ?? null;
					if ($firstArg instanceof StringLiteral) {
						$origin = $this->extractExternalOrigin($firstArg->getValue(), $siteHost);
						if (null !== $origin && !$baseline->matchesOrigin($origin)) {
							$findings[] = [
								'findingType' => ContentHealthConsentDriftIssue::TYPE_UNDECLARED_CONNECT_ORIGIN,
								'identifier' => $origin,
								'origin' => $origin,
								'path' => $path,
								'signal' => 'inline_js_ast',
							];
						}
					}
				}
			}
		});

		$traverser->traverse($ast);
	}

	private function extractExternalOrigin(string $rawUrl, string $siteHost): ?string
	{
		$url = trim($rawUrl);
		if ('' === $url || str_starts_with($url, '#') || str_starts_with($url, 'data:') || str_starts_with($url, 'blob:') || str_starts_with($url, 'javascript:')) {
			return null;
		}
		if (str_starts_with($url, '//')) {
			$url = 'https:'.$url;
		}
		if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
			return null;
		}

		$origin = UriHelper::extractOrigin($url);
		if (null === $origin) {
			return null;
		}
		$host = UriHelper::extractNormalizedHost($origin);
		$normalizedSiteHost = strtolower(explode(':', $siteHost, 2)[0]);
		if (null !== $host && '' !== $normalizedSiteHost && strtolower($host) === $normalizedSiteHost) {
			return null;
		}

		return strtolower($origin);
	}

	/**
	 * @return list<string>
	 */
	private function resolveTargetPaths(int $siteId, int $maxPages): array
	{
		$map = $this->internalLinkChecker->loadLivePagePathMap($siteId);
		$paths = array_values(array_unique(array_merge(['/'], array_keys($map))));

		return array_slice($paths, 0, max(1, $maxPages));
	}

	private function resolvePrimaryHost(Site $site): string
	{
		$raw = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		if (is_string($raw) && '' !== trim($raw)) {
			$withoutScheme = (string) preg_replace('#^https?://#i', '', trim($raw));

			return rtrim(explode('/', $withoutScheme, 2)[0], '/');
		}

		return 'localhost';
	}
}
