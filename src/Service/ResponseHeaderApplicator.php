<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use iikiti\CMS\Cache\Edge\CspHashModeProcessor;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class ResponseHeaderApplicator
{
	private const SECURITY_HEADERS = [
		'content-security-policy' => SecurityHeaderPolicy::HEADER_CSP,
		'content-security-policy-report-only' => SecurityHeaderPolicy::HEADER_CSP_REPORT_ONLY,
		'strict-transport-security' => SecurityHeaderPolicy::HEADER_HSTS,
		'x-frame-options' => SecurityHeaderPolicy::HEADER_FRAME_OPTIONS,
		'x-content-type-options' => SecurityHeaderPolicy::HEADER_CONTENT_TYPE_OPTIONS,
		'referrer-policy' => SecurityHeaderPolicy::HEADER_REFERRER_POLICY,
		'permissions-policy' => SecurityHeaderPolicy::HEADER_PERMISSIONS_POLICY,
		'cross-origin-opener-policy' => SecurityHeaderPolicy::HEADER_COOP,
		'cross-origin-embedder-policy' => SecurityHeaderPolicy::HEADER_COEP,
		'cross-origin-resource-policy' => SecurityHeaderPolicy::HEADER_CORP,
	];

	private readonly CspNonceProvider $nonces;
	private readonly CspHashModeProcessor $cspHashMode;

	public function __construct(
		private SecurityHeaderPolicy $security,
		#[Autowire('%iikiti_security_headers%')]
		private string $envMode,
		?CspNonceProvider $nonces = null,
		?CspHashModeProcessor $cspHashMode = null,
		private ?ProfilerTimer $timer = null,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
		$this->nonces = $nonces ?? new CspNonceProvider();
		$this->cspHashMode = $cspHashMode ?? new CspHashModeProcessor();
	}

	/** @param array<string,array{name:string,action:string,value?:string}> $rules */
	public function apply(Request $request, Response $response, array $rules, string $siteMode): void
	{
		if (null !== $this->timer) {
			$this->timer->measure('iikiti.security_headers.apply', fn () => $this->doApply($request, $response, $rules, $siteMode), 'security');

			return;
		}
		$this->doApply($request, $response, $rules, $siteMode);
	}

	/** @param array<string,array{name:string,action:string,value?:string}> $rules */
	private function doApply(Request $request, Response $response, array $rules, string $siteMode): void
	{
		$mode = $this->security->effectiveMode($this->envMode, $siteMode, $request->isSecure(), $response->isSuccessful());
		$edgeHashMode = true === $request->attributes->get('_iikiti_edge_csp_hash_mode');
		$nonce = 'on' === $mode ? ($edgeHashMode ? base64_encode(random_bytes(16)) : $this->nonces->getNonce($request)) : null;
		if (null !== $nonce && '' !== $nonce) {
			foreach ($this->security->renderHeaders([], $mode, $nonce) as $name => $value) {
				if (0 === strcasecmp($name, SecurityHeaderPolicy::HEADER_HSTS) && !$request->isSecure()) {
					continue;
				}
				$response->headers->set($name, $value);
			}
		}

		foreach ($rules as $key => $rule) {
			$name = $rule['name'];
			$securityName = self::SECURITY_HEADERS[strtolower($key)] ?? null;
			if (null !== $securityName && 'off' === $mode) {
				continue;
			}
			if ('remove' === $rule['action']) {
				$response->headers->remove($name);
				continue;
			}
			if (0 === strcasecmp($name, SecurityHeaderPolicy::HEADER_HSTS) && !$request->isSecure()) {
				// RFC 6797: never emit HSTS over plaintext HTTP, even under SITE_MODE_FORCED_ON.
				continue;
			}
			$value = $rule['value'] ?? '';
			if (null !== $securityName) {
				$rendered = $this->security->renderHeaders([['name' => $securityName, 'mode' => 'on', 'value' => $value]], $mode, $nonce);
				$value = $rendered[$securityName] ?? '';
			}
			$response->headers->set($name, $value);
		}

		if (true === $request->attributes->get('_iikiti_preview_response')) {
			$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
			$response->headers->set('CDN-Cache-Control', 'no-store');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
			$response->headers->set('Referrer-Policy', 'no-referrer');
		} elseif (true === $request->attributes->get('_iikiti_restricted_response')) {
			$response->headers->set('Cache-Control', 'private, no-store');
			$response->headers->set('CDN-Cache-Control', 'no-store');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
		}

		// Route- and site-scoped CSP frame-src extension for authenticated headless preview editors.
		$editorFrameOrigins = $request->attributes->get('_iikiti_editor_frame_src');
		if (is_array($editorFrameOrigins) && [] !== $editorFrameOrigins) {
			$this->appendFrameSrcOrigins($response, $editorFrameOrigins);
		}

		if (null !== $nonce && '' !== $nonce && !$response instanceof StreamedResponse && !$response instanceof BinaryFileResponse && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
			if (true === $request->attributes->get('_iikiti_edge_csp_hash_mode')) {
				if ($this->cspHashMode->apply($response, $nonce)) {
					return;
				}
				$request->attributes->set('_iikiti_edge_csp_hash_failed', true);
			}
		}
	}

	/**
	 * Safely appends validated origins to the response CSP `frame-src` directive
	 * without modifying `frame-ancestors` or affecting routes without the
	 * `_iikiti_editor_frame_src` request attribute.
	 *
	 * @param array<mixed> $rawOrigins
	 */
	private function appendFrameSrcOrigins(Response $response, array $rawOrigins): void
	{
		$safeOrigins = [];
		foreach ($rawOrigins as $origin) {
			if (!is_string($origin)) {
				continue;
			}
			$trimmed = rtrim(trim($origin), '/');
			if ('' === $trimmed || str_contains($trimmed, '*') || str_contains($trimmed, ';') || str_contains($trimmed, ' ')) {
				continue;
			}
			$origin = UriHelper::extractOrigin($trimmed);
			if (null === $origin) {
				continue;
			}
			$isHttps = str_starts_with($origin, 'https://');
			$isLocalDev = 'dev' === $this->environment && (
				str_starts_with($origin, 'http://localhost:') ||
				'http://localhost' === $origin ||
				str_starts_with($origin, 'http://127.0.0.1:') ||
				'http://127.0.0.1' === $origin
			);
			if (!$isHttps && !$isLocalDev) {
				continue;
			}
			$safeOrigins[$origin] = $origin;
		}
		if ([] === $safeOrigins) {
			return;
		}

		$csp = $response->headers->get(SecurityHeaderPolicy::HEADER_CSP, '');
		if ('' === $csp) {
			return;
		}

		$extra = implode(' ', array_values($safeOrigins));
		$directives = array_filter(array_map('trim', explode(';', $csp)), static fn (string $d): bool => '' !== $d);
		$found = false;
		$updated = [];
		foreach ($directives as $directive) {
			if (str_starts_with(strtolower($directive), 'frame-src ')) {
				$updated[] = $directive.' '.$extra;
				$found = true;
			} else {
				$updated[] = $directive;
			}
		}
		if (!$found) {
			$updated[] = "frame-src 'self' ".$extra;
		}

		$response->headers->set(SecurityHeaderPolicy::HEADER_CSP, implode('; ', $updated));
	}
}
