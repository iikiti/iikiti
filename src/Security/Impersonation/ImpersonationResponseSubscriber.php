<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Impersonation;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Injects a CSP-safe read-only "View As" exit banner on front-end HTML pages
 * (before `SecurityHeadersSubscriber` stamps the `<style>` nonce) and forces
 * non-cacheable headers on every impersonated response (after
 * `SecurityHeadersSubscriber`, before `EdgeCacheResponseSubscriber`).
 */
final readonly class ImpersonationResponseSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private ?CsrfTokenManagerInterface $csrfTokens = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => [
				// Before SecurityHeadersSubscriber (-10) so `<style>` receives the CSP nonce.
				['onKernelResponseBanner', -5],
				// After SecurityHeadersSubscriber (-10), before EdgeCacheResponseSubscriber (-20).
				['onKernelResponseHeaders', -15],
			],
		];
	}

	public function onKernelResponseBanner(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$context = $request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if (!$context instanceof ImpersonationContext) {
			return;
		}

		$path = $request->getPathInfo();
		if (
			'/api' === $path ||
			str_starts_with($path, '/api/') ||
			'/admin' === $path ||
			str_starts_with($path, '/admin/') ||
			str_starts_with($path, '/_profiler') ||
			str_starts_with($path, '/_wdt')
		) {
			return;
		}

		$response = $event->getResponse();
		$contentType = $response->headers->get('Content-Type', '');
		if (!str_contains(strtolower($contentType), 'text/html')) {
			return;
		}

		$status = $response->getStatusCode();
		if (!\in_array($status, [200, 403, 404], true)) {
			return;
		}

		$content = $response->getContent();
		if (false === $content || '' === $content) {
			return;
		}

		$username = htmlspecialchars($context->targetUsername, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$expires = htmlspecialchars($context->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('H:i \U\T\C'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$csrf = null !== $this->csrfTokens ?
			htmlspecialchars($this->csrfTokens->getToken('impersonation_exit')->getValue(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') :
			'';

		// Scoped <style> (zero inline style="" attributes) so strict CSP3 style-src nonces pass.
		$banner = sprintf(
			'<style>#iikiti-impersonation-banner{position:sticky;top:0;z-index:2147483647;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 16px;background:#b45309;color:#fff;font:600 13px/1.4 system-ui,-apple-system,sans-serif;box-shadow:0 1px 3px rgba(0,0,0,.2)}#iikiti-impersonation-banner form{margin:0}#iikiti-impersonation-banner button{cursor:pointer;border:1px solid rgba(255,255,255,.65);background:#78350f;color:#fff;border-radius:4px;padding:4px 10px;font:600 12px/1.2 system-ui,-apple-system,sans-serif}</style>'.
			'<div id="iikiti-impersonation-banner" role="region" aria-label="View As impersonation status">'.
			'<span>Viewing as <strong>%s</strong> (Read-Only) &middot; Expires %s</span>'.
			'<form method="post" action="/admin/impersonation/exit">'.
			'<input type="hidden" name="_csrf_token" value="%s">'.
			'<button type="submit">Exit View As</button>'.
			'</form></div>',
			$username,
			$expires,
			$csrf,
		);

		$updated = preg_replace_callback(
			'/<body\b[^>]*>/i',
			static fn (array $matches): string => $matches[0].$banner,
			$content,
			1,
		);
		if (\is_string($updated) && $updated !== $content) {
			$response->setContent($updated);
		}
	}

	public function onKernelResponseHeaders(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$context = $event->getRequest()->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if (!$context instanceof ImpersonationContext) {
			return;
		}

		$response = $event->getResponse();
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->set('Pragma', 'no-cache');
	}
}
