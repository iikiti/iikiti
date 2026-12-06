<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Auditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDeclarationRegistry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakFinding;
use iikiti\Extension\ConsentManagement\Entity\ConsentLeakScan;
use iikiti\Extension\ConsentManagement\Filter\ConsentResponseFilter;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Layer 1 PHP Static / HTTP / DOM / Cookie / Plugin-Manifest Leak Auditor.
 */
final readonly class ConsentLeakAuditorService
{
	private const NECESSARY_COOKIES = ['PHPSESSID', 'REMEMBERME', ConsentService::SESSION_COOKIE_NAME, 'MOCKSESSID'];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private ConsentDeclarationRegistry $declarationRegistry,
		private AuditRecorder $auditRecorder,
		private ?HttpKernelInterface $httpKernel = null,
		private ?PluginRegistry $pluginRegistry = null,
	) {
	}

	/**
	 * @param list<string> $urls
	 * @param list<string> $profiles
	 *
	 * @return array{scan:array<string,mixed>,findings:list<array<string,mixed>>}
	 */
	public function scanSite(Site $site, array $urls = ['/'], array $profiles = ['eu_anon', 'us_ca_gpc'], string $actorType = 'user'): array
	{
		$siteId = (int) ($site->getId() ?? 0);
		$safeUrls = [];
		foreach (array_slice($urls, 0, 20) as $u) {
			$trimmed = trim($u);
			if ('' === $trimmed || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
				continue;
			}
			if (str_starts_with($trimmed, '/admin') || str_starts_with($trimmed, '/api/') || str_starts_with($trimmed, '/_privacy/')) {
				continue;
			}
			$safeUrls[] = $trimmed;
		}
		if ([] === $safeUrls) {
			$safeUrls = ['/'];
		}

		$scan = new ConsentLeakScan($siteId, 'static_http', $profiles);
		$scan->setUrlsScanned(count($safeUrls));
		$this->entityManager->persist($scan);
		$this->entityManager->flush();

		$counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'info' => 0];
		$findingEntities = [];

		// 1. Plugin manifest compliance check
		foreach ($this->checkPluginManifests() as $raw) {
			$finding = new ConsentLeakFinding(
				scanId: $scan->getId(),
				siteId: $siteId,
				url: 'plugin://manifest',
				profile: 'static',
				layer: $raw['layer'],
				severity: $raw['severity'],
				resourceType: $raw['resourceType'],
				identifier: $raw['identifier'],
				offendingPlugin: $raw['offendingPlugin'],
				message: $raw['message'],
				remediation: $raw['remediation'],
			);
			$this->entityManager->persist($finding);
			$findingEntities[] = $finding;
			if (isset($counts[$raw['severity']])) {
				++$counts[$raw['severity']];
			}
		}

		// 2. HTTP / DOM / Cookie checks per URL & profile
		if (null !== $this->httpKernel) {
			$siteHost = $this->resolveSiteHost($site);
			foreach ($safeUrls as $url) {
				foreach ($profiles as $profile) {
					$subRequest = $this->buildProfileRequest($url, $profile, $siteHost);
					$subRequest->attributes->set(ConsentResponseFilter::AUDIT_SUBREQUEST_ATTRIBUTE, true);
					try {
						$response = $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST, false);
					} catch (\Throwable) {
						continue;
					}

					foreach ($this->analyzeResponse($response, $url, $siteHost) as $raw) {
						$finding = new ConsentLeakFinding(
							scanId: $scan->getId(),
							siteId: $siteId,
							url: $url,
							profile: $profile,
							layer: $raw['layer'],
							severity: $raw['severity'],
							resourceType: $raw['resourceType'],
							identifier: $raw['identifier'],
							offendingPlugin: $raw['offendingPlugin'],
							message: $raw['message'],
							remediation: $raw['remediation'],
						);
						$this->entityManager->persist($finding);
						$findingEntities[] = $finding;
						if (isset($counts[$raw['severity']])) {
							++$counts[$raw['severity']];
						}
					}
				}
			}
		}

		$scan->complete($counts);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Completed consent leak scan #%d (%d critical, %d high)', (int) $scan->getId(), $counts['critical'], $counts['high']),
			action: 'consent_leak_scan_completed',
			objectType: 'ConsentLeakScan',
			objectId: $scan->getId(),
			beforeState: null,
			afterState: $counts,
			siteId: $siteId,
			actorType: $actorType,
		);

		return [
			'scan' => $scan->toArray(),
			'findings' => array_map(static fn (ConsentLeakFinding $f): array => $f->toArray(), $findingEntities),
		];
	}

	/**
	 * Pure response analyzer (directly unit-testable without kernel sub-requests).
	 *
	 * @return list<array{
	 *   layer:string,
	 *   severity:string,
	 *   resourceType:string,
	 *   identifier:string,
	 *   offendingPlugin:?string,
	 *   message:string,
	 *   remediation:string
	 * }>
	 */
	public function analyzeResponse(Response $response, string $url, string $firstPartyHost = ''): array
	{
		$findings = [];
		$host = strtolower($firstPartyHost);

		// A. HttpCookieLeakCheck
		foreach ($response->headers->getCookies() as $cookie) {
			$name = $cookie->getName();
			if (in_array($name, self::NECESSARY_COOKIES, true) || str_starts_with($name, 'csrf_')) {
				continue;
			}
			$declared = $this->declarationRegistry->matchCookie($name);
			if (null !== $declared && ConsentCategory::NECESSARY === $declared->category) {
				continue;
			}
			$findings[] = [
				'layer' => 'http_cookie',
				'severity' => null === $declared ? 'critical' : 'high',
				'resourceType' => 'cookie',
				'identifier' => $name,
				'offendingPlugin' => $declared?->serviceKey,
				'message' => sprintf('Non-necessary Set-Cookie "%s" emitted before consent on %s.', $name, $url),
				'remediation' => 'Declare the cookie in ConsentDeclarationProviderInterface and ensure ConsentCookieEnforcementSubscriber strips it pre-consent.',
			];
		}

		$html = $response->getContent();
		if (!is_string($html) || '' === $html) {
			return $findings;
		}

		$this->inspectHtmlDocument($html, $host, $findings, 0);

		return $findings;
	}

	/**
	 * @param list<array{
	 *   layer:string,
	 *   severity:string,
	 *   resourceType:string,
	 *   identifier:string,
	 *   offendingPlugin:?string,
	 *   message:string,
	 *   remediation:string
	 * }> $findings
	 */
	private function inspectHtmlDocument(string $html, string $host, array &$findings, int $depth): void
	{
		if ($depth > 4) {
			return;
		}

		$dom = IndexedHtmlDocument::createFromString($html, LIBXML_COMPACT | LIBXML_NOERROR);

		// B. HtmlScriptLeakCheck (HTML <script src> and SVG <script href|xlink:href>)
		foreach ($dom->querySelectorAll('script') as $script) {
			if ('1' === $script->getAttribute('data-consent-blocked') || 'text/plain' === strtolower($script->getAttribute('type') ?? '')) {
				continue;
			}
			$src = $script->getAttribute('src') ?? $script->getAttribute('href') ?? $script->getAttribute('xlink:href');
			if (null !== $src && '' !== $src && $this->isThirdPartyUrl($src, $host)) {
				$findings[] = [
					'layer' => 'html_script',
					'severity' => 'critical',
					'resourceType' => 'script',
					'identifier' => $src,
					'offendingPlugin' => null,
					'message' => sprintf('Ungated third-party <script src="%s"> rendered pre-consent.', $src),
					'remediation' => 'Register the service domain in Consent Management or emit an inert type="text/plain" data-consent-category script.',
				];
			}
		}

		// C. HtmlEmbedLeakCheck (including <iframe srcdoc="...">)
		foreach ($dom->querySelectorAll('iframe') as $iframe) {
			$src = $iframe->getAttribute('src');
			if (null !== $src && '' !== $src && $this->isThirdPartyUrl($src, $host)) {
				$findings[] = [
					'layer' => 'html_iframe',
					'severity' => 'high',
					'resourceType' => 'iframe',
					'identifier' => $src,
					'offendingPlugin' => null,
					'message' => sprintf('Ungated third-party <iframe src="%s"> rendered pre-consent.', $src),
					'remediation' => 'Wrap the iframe with iikiti_consent_embed() or EmbedConsentGateInterface.',
				];
			}
			$srcdoc = $iframe->getAttribute('srcdoc');
			if (null !== $srcdoc && '' !== trim($srcdoc)) {
				$this->inspectHtmlDocument($srcdoc, $host, $findings, $depth + 1);
			}
		}

		// D. HtmlPreconnectLeakCheck
		foreach ($dom->querySelectorAll('link[rel][href]') as $link) {
			$relAttr = strtolower($link->getAttribute('rel') ?? '');
			$split = preg_split('/\s+/', trim($relAttr));
			$relTokens = is_array($split) ? $split : [];
			$matchedRel = array_find($relTokens, static fn (string $token): bool => in_array($token, ['preconnect', 'dns-prefetch', 'preload'], true));
			if (null === $matchedRel) {
				continue;
			}
			$href = $link->getAttribute('href');
			if (null !== $href && '' !== $href && $this->isThirdPartyUrl($href, $host)) {
				$findings[] = [
					'layer' => 'html_preconnect',
					'severity' => 'medium',
					'resourceType' => 'link',
					'identifier' => $href,
					'offendingPlugin' => null,
					'message' => sprintf('Third-party <link rel="%s" href="%s"> leaks visitor IP pre-consent.', $matchedRel, $href),
					'remediation' => 'Remove static third-party preconnect hints or register the domain so ConsentResponseFilter neutralizes it.',
				];
			}
		}

		// E. Recursively inspect inert <template> innerHTML (PHP 8.4/8.5 ext/dom does not descend into <template>).
		foreach ($dom->querySelectorAll('template') as $template) {
			$inner = $template->element()->innerHTML;
			if ('' !== trim($inner)) {
				$this->inspectHtmlDocument($inner, $host, $findings, $depth + 1);
			}
		}
	}

	/**
	 * @return list<array{
	 *   layer:string,
	 *   severity:string,
	 *   resourceType:string,
	 *   identifier:string,
	 *   offendingPlugin:?string,
	 *   message:string,
	 *   remediation:string
	 * }>
	 */
	private function checkPluginManifests(): array
	{
		if (null === $this->pluginRegistry) {
			return [];
		}
		$findings = [];
		foreach ($this->pluginRegistry->getManifests() as $manifest) {
			if (null !== $manifest->siteUi && [] === $manifest->privacy) {
				$findings[] = [
					'layer' => 'plugin_manifest',
					'severity' => 'medium',
					'resourceType' => 'plugin',
					'identifier' => $manifest->slug,
					'offendingPlugin' => $manifest->slug,
					'message' => sprintf('Plugin "%s" ships site_ui assets without a "privacy" declaration in plugin.json.', $manifest->slug),
					'remediation' => 'Add a "privacy" block to plugin.json and/or implement ConsentDeclarationProviderInterface.',
				];
			}
		}

		return $findings;
	}

	private function buildProfileRequest(string $url, string $profile, string $siteHost): Request
	{
		$req = Request::create($url, 'GET', [], [], [], ['HTTP_HOST' => $siteHost, 'SERVER_NAME' => $siteHost]);
		if ('eu_anon' === $profile) {
			$req->headers->set('X-Geo-Country', 'DE');
		} elseif ('us_ca_gpc' === $profile) {
			$req->headers->set('X-Geo-Country', 'US');
			$req->headers->set('X-Geo-Region', 'CA');
			$req->headers->set('Sec-GPC', '1');
		}

		return $req;
	}

	private function resolveSiteHost(Site $site): string
	{
		$domain = $site->getProperties()->get('domain')?->getValue();
		if (is_string($domain) && '' !== trim($domain)) {
			return strtolower(trim($domain));
		}

		return 'localhost';
	}

	private function isThirdPartyUrl(string $url, string $firstPartyHost): bool
	{
		$targetHost = UriHelper::extractNormalizedHost($url, stripIpv6Brackets: false, stripTrailingDot: true, allowProtocolRelative: true);
		if (!is_string($targetHost) || '' === $targetHost) {
			return false;
		}
		$targetHost = strtolower($targetHost);
		if ('' === $firstPartyHost) {
			return true;
		}

		return $targetHost !== $firstPartyHost && !str_ends_with($targetHost, '.'.$firstPartyHost);
	}
}
