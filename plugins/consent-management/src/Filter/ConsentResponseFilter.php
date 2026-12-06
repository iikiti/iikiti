<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Filter;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDecision;
use iikiti\CMS\Consent\ConsentDeclarationRegistry;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Filters\AbstractFilter;
use iikiti\CMS\Filters\ResponseFilterInterface;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ConsentManagement\Repository\ConsentServiceDefinitionRepository;
use iikiti\Extension\ConsentManagement\Service\BuiltinServiceCatalog;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Single-pass HTML5 response filter extending {@see AbstractFilter} so
 * mutations on the shared IndexedHtmlDocument are preserved by OutputParser.
 *
 * Uses a deterministic fail-closed default for anonymous requests without a
 * consent cookie; marks personalized responses `Cache-Control: private, no-store`.
 */
final class ConsentResponseFilter extends AbstractFilter implements ResponseFilterInterface
{
	public const AUDIT_SUBREQUEST_ATTRIBUTE = '_iikiti_consent_audit_subrequest';

	/** @var list<string> */
	private const BLOCKED_LINK_RELS = ['preconnect', 'dns-prefetch', 'preload', 'prefetch', 'modulepreload', 'stylesheet'];

	public function __construct(
		private readonly ConsentGateInterface $consentGate,
		private readonly ConsentDeclarationRegistry $declarationRegistry,
		private readonly ?ConsentService $consentService = null,
		private readonly ?ConsentServiceDefinitionRepository $serviceRepository = null,
	) {
	}

	public function getPriority(): int
	{
		return -50;
	}

	public function filter(ResponseEvent $event): void
	{
		$request = $event->getRequest();
		$isAudited = true === $request->attributes->get(self::AUDIT_SUBREQUEST_ATTRIBUTE);
		if ((!$event->isMainRequest() && !$isAudited) || !SiteRegistry::hasCurrent()) {
			return;
		}

		$path = $request->getPathInfo();
		if (str_starts_with($path, '/admin') || str_starts_with($path, '/api/') || str_starts_with($path, '/_privacy/')) {
			return;
		}

		$response = $event->getResponse();
		$contentType = $response->headers->get('Content-Type') ?? '';
		if ('' !== $contentType && !str_contains(strtolower($contentType), 'text/html')) {
			return;
		}

		$site = SiteRegistry::getCurrent();
		if (!$this->consentGate->isEnforcedForSite($site)) {
			return;
		}

		$hasConsentCookie = $request->cookies->has(ConsentService::SESSION_COOKIE_NAME);
		$decision = $hasConsentCookie ? $this->consentGate->resolveDecision($request, $site) : null;
		if ($hasConsentCookie) {
			$response->headers->set('Cache-Control', 'private, no-store');
		}

		$groupId = null;
		if (null !== $this->consentService) {
			$ctx = $this->consentService->resolveGroupContext($site);
			$groupId = $ctx['group']?->getId();
		}

		$serviceMap = $this->buildDomainServiceMap($groupId);
		$host = strtolower($request->getHost());

		$document = self::getHtmlDocument($event);
		if ($this->mutateDom($document->document(), $host, $serviceMap, $decision)) {
			self::saveHtmlDocument($event, $document);
		}
	}

	/**
	 * Standalone HTML5 rewriter for unit tests and static analysis.
	 *
	 * @param array<string,array{serviceKey:string,name:string,category:string,blockingMode:string,privacyPolicyUrl:?string}> $serviceMap
	 */
	public function rewriteHtml(
		string $html,
		string $firstPartyHost,
		array $serviceMap,
		?ConsentDecision $decision,
	): string {
		$dom = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
		if (!$this->mutateDom($dom, $firstPartyHost, $serviceMap, $decision)) {
			return $html;
		}

		return $dom->saveHtml();
	}

	/**
	 * @param array<string,array{serviceKey:string,name:string,category:string,blockingMode:string,privacyPolicyUrl:?string}> $serviceMap
	 */
	private function mutateDom(
		\Dom\HTMLDocument $dom,
		string $firstPartyHost,
		array $serviceMap,
		?ConsentDecision $decision,
	): bool {
		$changed = false;
		$embedSeq = 0;

		// 1. Neutralize non-consented <script> tags
		$scripts = [];
		foreach ($dom->getElementsByTagName('script') as $s) {
			$scripts[] = $s;
		}
		foreach ($scripts as $script) {
			if ('1' === $script->getAttribute('data-consent-blocked') || '1' === $script->getAttribute('data-consent-embed-template')) {
				continue;
			}
			$explicitCategory = $script->getAttribute('data-consent-category') ?? '';
			$src = $script->getAttribute('src') ?? '';
			$matched = '' !== $src ? $this->matchServiceByUrl($src, $firstPartyHost, $serviceMap) : null;
			if (null !== $matched && 'iframe' === $matched['blockingMode']) {
				$matched = null;
			}

			$category = '' !== $explicitCategory ? $explicitCategory : ($matched['category'] ?? null);
			$attrService = $script->getAttribute('data-consent-service') ?? '';
			$serviceKey = '' !== $attrService ? $attrService : ($matched['serviceKey'] ?? null);

			if (null === $category || ConsentCategory::NECESSARY === $category) {
				continue;
			}
			if (null !== $decision && (null !== $serviceKey ? $decision->isServiceAllowed($serviceKey, $category) : $decision->isCategoryAllowed($category))) {
				continue;
			}

			$script->setAttribute('data-consent-blocked', '1');
			$script->setAttribute('data-consent-category', $category);
			if (null !== $serviceKey) {
				$script->setAttribute('data-consent-service', $serviceKey);
			}
			if ('' !== $src) {
				$script->setAttribute('data-consent-src', $src);
				$script->removeAttribute('src');
			}
			$origType = $script->getAttribute('type') ?? '';
			if ('' !== $origType && 'text/plain' !== $origType) {
				$script->setAttribute('data-consent-type', $origType);
			}
			$script->setAttribute('type', 'text/plain');
			$changed = true;
		}

		// 2. Neutralize third-party <link rel="preconnect|dns-prefetch|preload|prefetch|modulepreload|stylesheet">
		$links = [];
		foreach ($dom->getElementsByTagName('link') as $l) {
			$links[] = $l;
		}
		foreach ($links as $link) {
			$relRaw = strtolower(trim($link->getAttribute('rel') ?? ''));
			$relTokens = '' !== $relRaw ? preg_split('/\s+/', $relRaw) : [];
			$matchedRels = is_array($relTokens) ? array_intersect($relTokens, self::BLOCKED_LINK_RELS) : [];
			if ([] === $matchedRels) {
				continue;
			}
			$href = $link->getAttribute('href') ?? '';
			$matched = '' !== $href ? $this->matchServiceByUrl($href, $firstPartyHost, $serviceMap) : null;
			if (null === $matched) {
				continue;
			}
			if (null !== $decision && $decision->isServiceAllowed($matched['serviceKey'], $matched['category'])) {
				continue;
			}
			$meta = $dom->createElement('meta');
			$meta->setAttribute('name', 'iikiti-consent-link');
			$meta->setAttribute('data-consent-rel', $relRaw);
			$meta->setAttribute('data-consent-href', $href);
			$meta->setAttribute('data-consent-category', $matched['category']);
			$meta->setAttribute('data-consent-service', $matched['serviceKey']);
			$link->parentNode?->replaceChild($meta, $link);
			$changed = true;
		}

		// 3. Neutralize non-consented <iframe> elements (including srcdoc)
		$iframes = [];
		foreach ($dom->getElementsByTagName('iframe') as $f) {
			$iframes[] = $f;
		}
		foreach ($iframes as $iframe) {
			if ($this->isInsideConsentEmbed($iframe)) {
				continue;
			}
			$src = $iframe->getAttribute('src') ?? '';
			$hasSrcdoc = $iframe->hasAttribute('srcdoc');
			$matched = '' !== $src ? $this->matchServiceByUrl($src, $firstPartyHost, $serviceMap) : null;
			if (null === $matched && $hasSrcdoc) {
				$matched = ['serviceKey' => 'inline_iframe', 'name' => 'Embedded Content', 'category' => ConsentCategory::EMBEDDED_MEDIA, 'blockingMode' => 'iframe', 'privacyPolicyUrl' => null];
			}
			if (null === $matched || 'script' === $matched['blockingMode']) {
				continue;
			}
			if (null !== $decision && $decision->isServiceAllowed($matched['serviceKey'], $matched['category'])) {
				continue;
			}

			++$embedSeq;
			$templateId = 'iikiti-embed-'.substr(hash('sha256', $src.'|'.$embedSeq), 0, 12).'-'.$embedSeq;
			$rawIframeHtml = $dom->saveHtml($iframe);
			$encodedHtml = json_encode($rawIframeHtml, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

			$payloadScript = $dom->createElement('script');
			$payloadScript->setAttribute('type', 'application/json');
			$payloadScript->setAttribute('id', $templateId);
			$payloadScript->setAttribute('data-consent-embed-template', '1');
			$payloadScript->textContent = $encodedHtml;

			$placeholder = $dom->createElement('div');
			$placeholder->setAttribute('class', 'iikiti-consent-placeholder');
			$placeholder->setAttribute('data-consent-embed', '1');
			$placeholder->setAttribute('data-consent-service', $matched['serviceKey']);
			$placeholder->setAttribute('data-consent-category', $matched['category']);
			$placeholder->setAttribute('data-consent-template-id', $templateId);

			$title = $dom->createElement('p');
			$title->textContent = sprintf('External content from %s is blocked until you consent.', $matched['name']);
			$title->setAttribute('class', 'iikiti-consent-placeholder__text');
			$placeholder->appendChild($title);

			$actions = $dom->createElement('div');
			$actions->setAttribute('class', 'iikiti-consent-placeholder__actions');

			$btnOnce = $dom->createElement('button');
			$btnOnce->textContent = 'Load once';
			$btnOnce->setAttribute('type', 'button');
			$btnOnce->setAttribute('class', 'iikiti-consent-placeholder__btn iikiti-consent-placeholder__btn--once');
			$btnOnce->setAttribute('data-consent-action', 'unlock-once');
			$actions->appendChild($btnOnce);

			$btnAlways = $dom->createElement('button');
			$btnAlways->textContent = sprintf('Always allow %s', $matched['name']);
			$btnAlways->setAttribute('type', 'button');
			$btnAlways->setAttribute('class', 'iikiti-consent-placeholder__btn iikiti-consent-placeholder__btn--always');
			$btnAlways->setAttribute('data-consent-action', 'unlock-always');
			$actions->appendChild($btnAlways);

			$placeholder->appendChild($actions);
			$placeholder->appendChild($payloadScript);

			$iframe->parentNode?->replaceChild($placeholder, $iframe);
			$changed = true;
		}

		return $changed;
	}

	private function isInsideConsentEmbed(\Dom\Node $node): bool
	{
		$parent = $node->parentNode;
		while (null !== $parent) {
			if ($parent instanceof \Dom\Element && '1' === $parent->getAttribute('data-consent-embed')) {
				return true;
			}
			$parent = $parent->parentNode;
		}

		return false;
	}

	/**
	 * @return array<string,array{serviceKey:string,name:string,category:string,blockingMode:string,privacyPolicyUrl:?string}>
	 */
	private function buildDomainServiceMap(?int $groupId): array
	{
		$map = [];
		foreach (BuiltinServiceCatalog::all() as $svc) {
			foreach (($svc['domains'] ?? []) as $domain) {
				$map[strtolower((string) $domain)] = [
					'serviceKey' => (string) $svc['serviceKey'],
					'name' => (string) $svc['name'],
					'category' => (string) $svc['category'],
					'blockingMode' => (string) ($svc['blockingMode'] ?? 'all'),
					'privacyPolicyUrl' => is_string($svc['privacyPolicyUrl'] ?? null) ? $svc['privacyPolicyUrl'] : null,
				];
			}
		}
		foreach ($this->declarationRegistry->allServices() as $svc) {
			foreach ($svc->domains as $domain) {
				$map[strtolower($domain)] = [
					'serviceKey' => $svc->serviceKey,
					'name' => $svc->name,
					'category' => $svc->category,
					'blockingMode' => 'all',
					'privacyPolicyUrl' => $svc->privacyPolicyUrl,
				];
			}
		}
		if (null !== $this->serviceRepository) {
			foreach ($this->serviceRepository->findEnabledForGroup($groupId) as $svc) {
				foreach ($svc->getDomains() as $domain) {
					$map[strtolower($domain)] = [
						'serviceKey' => $svc->getServiceKey(),
						'name' => $svc->getName(),
						'category' => $svc->getCategory(),
						'blockingMode' => $svc->getBlockingMode(),
						'privacyPolicyUrl' => $svc->getPrivacyPolicyUrl(),
					];
				}
			}
		}

		return $map;
	}

	/**
	 * @param array<string,array{serviceKey:string,name:string,category:string,blockingMode:string,privacyPolicyUrl:?string}> $serviceMap
	 *
	 * @return array{serviceKey:string,name:string,category:string,blockingMode:string,privacyPolicyUrl:?string}|null
	 */
	private function matchServiceByUrl(string $url, string $firstPartyHost, array $serviceMap): ?array
	{
		$host = UriHelper::extractNormalizedHost($url, stripIpv6Brackets: false, stripTrailingDot: true, allowProtocolRelative: true);
		if (!is_string($host) || '' === $host) {
			return null;
		}
		$host = strtolower($host);
		if ('' !== $firstPartyHost && ($host === $firstPartyHost || str_ends_with($host, '.'.$firstPartyHost))) {
			return null;
		}

		foreach ($serviceMap as $domain => $meta) {
			if ($host === $domain || str_ends_with($host, '.'.$domain)) {
				return $meta;
			}
		}

		return null;
	}
}
