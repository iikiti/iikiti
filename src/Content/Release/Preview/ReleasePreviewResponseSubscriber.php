<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Preview;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces non-overridable no-store/noindex security headers and injects a
 * lightweight CSP-safe floating Release Preview banner on HTML responses when
 * {@see ReleasePreviewContext} is active.
 */
final readonly class ReleasePreviewResponseSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private ReleasePreviewContext $previewContext,
		private ReleasePreviewSigner $signer,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -20],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$response = $event->getResponse();

		if (true === $request->attributes->get('_iikiti_clear_release_preview_cookie')) {
			$response->headers->setCookie(Cookie::create(
				name: ReleasePreviewSigner::COOKIE_NAME,
				value: '',
				expire: 1,
				path: '/',
				secure: $request->isSecure(),
				httpOnly: true,
				sameSite: Cookie::SAMESITE_LAX,
			));
		}

		if (!$this->previewContext->isActive()) {
			return;
		}

		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$response->headers->set('Referrer-Policy', 'no-referrer');
		$response->headers->set('Vary', 'Cookie', false);
		if (true === $request->attributes->get('_iikiti_release_preview_via_header')) {
			$response->headers->set('Vary', ReleasePreviewSigner::SPLIT_HEADER_NAME, false);
		}

		$contentType = $response->headers->get('Content-Type', '');
		if (!str_contains(strtolower($contentType), 'text/html')) {
			return;
		}

		$content = $response->getContent();
		if (!is_string($content) || '' === $content || !str_contains($content, '</body>')) {
			return;
		}

		$release = $this->previewContext->getRelease();
		$rawCookie = $this->previewContext->getRawCookieValue() ?? '';
		if (null === $release) {
			return;
		}

		$exitToken = $this->signer->buildExitToken($rawCookie);
		$name = htmlspecialchars($release->getName(), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
		$status = htmlspecialchars($release->getReleaseStatus(), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
		$itemCount = $this->previewContext->getItemCount();
		$returnPath = htmlspecialchars($this->signer->sanitizeRelativePath($request->getPathInfo(), '/'), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

		$banner = sprintf(
			'<style>#iikiti-release-preview-bar{position:fixed;bottom:16px;right:16px;z-index:2147483647;background:#111827;color:#f9fafb;padding:10px 14px;border-radius:8px;box-shadow:0 8px 24px rgba(0,0,0,.3);font-family:system-ui,-apple-system,sans-serif;font-size:13px;display:flex;align-items:center;gap:12px}#iikiti-release-preview-bar form{margin:0}#iikiti-release-preview-bar button{background:#ef4444;color:#fff;border:0;border-radius:5px;padding:4px 10px;cursor:pointer;font-weight:600}</style>'.
			'<div id="iikiti-release-preview-bar" role="region" aria-label="Release Preview">'.
			'<span><strong>Release Preview:</strong> %s (%s &middot; %d items)</span>'.
			'<form method="post" action="/_release-preview/exit">'.
			'<input type="hidden" name="_exit_token" value="%s" />'.
			'<input type="hidden" name="return_path" value="%s" />'.
			'<button type="submit">Exit Preview</button>'.
			'</form></div>',
			$name,
			$status,
			$itemCount,
			htmlspecialchars($exitToken, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
			$returnPath,
		);

		$pos = strripos($content, '</body>');
		if (false !== $pos) {
			$response->setContent(substr($content, 0, $pos).$banner.substr($content, $pos));
		}
	}
}
