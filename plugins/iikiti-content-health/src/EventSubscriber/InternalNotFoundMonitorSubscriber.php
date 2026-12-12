<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\EventSubscriber;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use iikiti\Extension\ContentHealth\Service\InternalLinkChecker;
use iikiti\Extension\ContentHealth\Service\InternalNotFoundMonitorService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Zero-latency passive 404 monitor: performs fast in-memory same-domain
 * Referer filtering on `KernelEvents::RESPONSE` and defers rate-limit checks,
 * in-process referrer-not-404 validation, and DB upsert to `KernelEvents::TERMINATE`.
 */
final readonly class InternalNotFoundMonitorSubscriber implements EventSubscriberInterface
{
	private const ATTR_PENDING = '_iikiti_ch_404_pending';

	/** @var list<string> */
	private const IGNORED_PREFIXES = ['/wp-login', '/wp-admin', '/.env', '/.git', '/favicon.ico', '/robots.txt', '/build/'];

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private InternalLinkChecker $internalChecker,
		private InternalNotFoundMonitorService $monitor,
		private Security $security,
		private ?string $applicationRole = null,
		private string $appSecret = '',
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -20],
			KernelEvents::TERMINATE => ['onKernelTerminate', -20],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest() || 'consumer' === $this->applicationRole) {
			return;
		}
		if (Response::HTTP_NOT_FOUND !== $event->getResponse()->getStatusCode()) {
			return;
		}

		$request = $event->getRequest();
		if (!in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true)) {
			return;
		}
		if ($request->query->has('edit') && $this->security->isGranted('ROLE_EDITOR')) {
			return;
		}

		$rawReferer = $request->headers->get('Referer');
		if (!is_string($rawReferer) || '' === trim($rawReferer)) {
			return;
		}

		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || !$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return;
		}

		$parsedRef = UriHelper::parseAbsoluteAuthorityUrl($rawReferer, ['http', 'https'], allowCredentials: false, maxLength: 2048);
		if (null === $parsedRef) {
			return;
		}

		$refHost = strtolower(rtrim((string) $parsedRef->getAsciiHost(), '.'));
		$reqHost = strtolower(rtrim($request->getHost(), '.'));
		if ('' === $refHost || $refHost !== $reqHost) {
			return;
		}

		$normalizedPath = $this->internalChecker->normalizePath($request->getPathInfo());
		$rawRefPath = $parsedRef->getPath();
		$normalizedRefPath = $this->internalChecker->normalizePath('' !== $rawRefPath ? $rawRefPath : '/');
		if (null === $normalizedPath || null === $normalizedRefPath || $normalizedPath === $normalizedRefPath) {
			return;
		}

		$lowerPath = strtolower($normalizedPath);
		foreach (self::IGNORED_PREFIXES as $prefix) {
			if (str_starts_with($lowerPath, $prefix)) {
				return;
			}
		}

		$request->attributes->set(self::ATTR_PENDING, [
			'siteId' => (int) $siteId,
			'path' => $normalizedPath,
			'referrerPath' => $normalizedRefPath,
			'clientIpHash' => hash_hmac('sha256', $request->getClientIp() ?? 'unknown', '' !== $this->appSecret ? $this->appSecret : 'iikiti-ch-404'),
		]);
	}

	public function onKernelTerminate(TerminateEvent $event): void
	{
		$pending = $event->getRequest()->attributes->get(self::ATTR_PENDING);
		if (!is_array($pending)) {
			return;
		}

		try {
			$this->monitor->recordIfValid(
				(int) $pending['siteId'],
				(string) $pending['path'],
				(string) $pending['referrerPath'],
				(string) $pending['clientIpHash'],
			);
		} catch (\Throwable) {
			// Passive monitor must fail silently after the 404 response is sent
		}
	}
}
