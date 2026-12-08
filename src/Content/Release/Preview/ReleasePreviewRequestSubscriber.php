<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Preview;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterRegistry;
use iikiti\CMS\Entity\Content\ContentReleasePreviewLink;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;
use iikiti\CMS\Repository\Content\ContentReleasePreviewLinkRepository;
use iikiti\CMS\Repository\Object\ContentReleaseRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Activates site-wide Release Preview overlays on live public requests when a
 * verified signed `__iikiti_rel_preview` cookie (or self-authenticating
 * `X-IIKITI-RELEASE-PREVIEW-TOKEN` header in split API/Consumer mode) is present.
 *
 * Zero-overhead fast path: returns immediately with zero DB queries when absent
 * or on non-live routes (`/admin`, `/api/admin`, `/api/editor`, `?edit`, etc.).
 */
final readonly class ReleasePreviewRequestSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private PublishedContentContext $publishedContentContext,
		private ReleasePreviewContext $previewContext,
		private ReleasePreviewSigner $signer,
		private ContentReleasePreviewLinkRepository $links,
		private ContentReleaseRepository $releases,
		private ContentReleaseItemRepository $items,
		private ReleaseItemAdapterRegistry $adapters,
		private ?RequestCacheTagCollector $cacheTags = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		// Run after PublishedFilterRequestSubscriber (0) and before RedirectRequestSubscriber (-5).
		return [
			KernelEvents::REQUEST => ['onKernelRequest', -1],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		// Route-scope guard: never activate preview overlays on admin/editor/content/internal/?edit routes.
		if (!$this->publishedContentContext->isLive()) {
			return;
		}

		$request = $event->getRequest();
		$fromCookie = true;
		$rawToken = $request->cookies->get(ReleasePreviewSigner::COOKIE_NAME);
		if (!is_string($rawToken) || '' === $rawToken) {
			// Split Consumer -> API mode: self-authenticating signed token forwarded in header.
			$headerToken = $request->headers->get(ReleasePreviewSigner::SPLIT_HEADER_NAME);
			if (!is_string($headerToken) || '' === $headerToken) {
				return;
			}
			$rawToken = $headerToken;
			$fromCookie = false;
		}

		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId) {
			return;
		}

		$parsed = $this->signer->parseCookieValue($rawToken);
		if (null === $parsed) {
			if ($fromCookie) {
				$request->attributes->set('_iikiti_clear_release_preview_cookie', true);
			}

			return;
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$link = $this->links->findByTokenId($parsed['tokenId']);
		if (
			!$link instanceof ContentReleasePreviewLink ||
			$link->getSiteId() !== (int) $siteId ||
			$link->isRevoked() ||
			$link->getExpiresAt() <= $now ||
			!$this->signer->verifyCookieSignature($link, $parsed['exp'], $parsed['sig'], $now->getTimestamp())
		) {
			if ($fromCookie) {
				$request->attributes->set('_iikiti_clear_release_preview_cookie', true);
			}

			return;
		}

		$release = $this->releases->findByIdForSite($link->getReleaseId(), (int) $siteId);
		if (!$release instanceof ContentRelease || !$release->isPreviewable()) {
			if ($fromCookie) {
				$request->attributes->set('_iikiti_clear_release_preview_cookie', true);
			}

			return;
		}

		$releaseItems = $this->items->findForRelease((int) $release->getId());
		$overlay = new ReleasePreviewOverlayBag();
		// Load unpublished draft targets unfiltered so buildPreviewOverlay() can resolve them into the overlay bag.
		$this->publishedContentContext->runUnfiltered(function () use ($releaseItems, $site, $overlay): void {
			foreach ($releaseItems as $item) {
				$adapter = $this->adapters->getByKey($item->getAdapterKey());
				if (null !== $adapter && $adapter->isAvailableForSite($site)) {
					$adapter->buildPreviewOverlay($site, $item, $overlay);
				}
			}
		});

		$this->previewContext->activate($release, $link, $overlay, $rawToken, count($releaseItems));
		$this->publishedContentContext->setReleasePreview(
			(int) $release->getId(),
			$overlay->getIncludeObjectIds(),
			$overlay->getExcludeObjectIds(),
		);
		$this->cacheTags?->markUncacheable('release-preview');
		$request->attributes->set('_iikiti_preview_response', true);
		if (!$fromCookie) {
			$request->attributes->set('_iikiti_release_preview_via_header', true);
		}
	}
}
