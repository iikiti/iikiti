<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Controller\Web;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BrandPortalWebController extends AbstractController
{
	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
	) {
	}

	#[Route('/brand-portal/{slug}', name: 'web_brand_portal_show', methods: ['GET'])]
	public function portal(string $slug): Response
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException();
		}
		$site = SiteRegistry::getCurrent();
		if (!$this->activationChecker->isActiveForSite('iikiti-brand-portal', $site)) {
			throw $this->createNotFoundException();
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode() && null === $this->getUser()) {
			throw $this->createNotFoundException();
		}

		$response = $this->render('@BrandPortal/portal.html.twig', [
			'mode' => 'portal',
			'identifier' => $slug,
			'apiUrl' => '/api/public/brand-portal/portals/'.urlencode($slug),
		]);
		$this->applySecurityHeaders($response);

		return $response;
	}

	#[Route('/share/{token}', name: 'web_brand_share_show', methods: ['GET'])]
	public function share(string $token): Response
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException();
		}
		$site = SiteRegistry::getCurrent();
		if (!$this->activationChecker->isActiveForSite('iikiti-brand-portal', $site)) {
			throw $this->createNotFoundException();
		}

		$response = $this->render('@BrandPortal/portal.html.twig', [
			'mode' => 'share',
			'identifier' => $token,
			'apiUrl' => '/api/public/brand-portal/share/'.urlencode($token),
		]);
		$this->applySecurityHeaders($response);

		return $response;
	}

	private function applySecurityHeaders(Response $response): void
	{
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$response->headers->set('Referrer-Policy', 'no-referrer');
	}
}
