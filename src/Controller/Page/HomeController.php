<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetLoginRedirectResolver;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Security\TargetPathStorage;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\PageRendering;
use iikiti\CMS\Web\BlockEditor\PublicPageApiProxy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Homepage controller.
 */
#[AsController]
class HomeController extends AppController
{
	/** @param \Closure():PageRendering $pageRendering */
	public function __construct(
		Security $security,
		ContainerInterface $container,
		#[AutowireServiceClosure(PageRendering::class)]
		private readonly \Closure $pageRendering,
		private readonly PublicPageApiProxy $apiProxy,
		private readonly MfaAuthenticationGate $mfaGate,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		#[Autowire('%public_page_render_via_api%')]
		private readonly bool $publicPageRenderViaApi = false,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		private readonly ?TargetPathStorage $targetPathStorage = null,
		private readonly ?IntranetLoginRedirectResolver $loginRedirectResolver = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/', name: 'home', priority: 0, format: 'html')]
	public function index(Request $request): Response
	{
		if ('consumer' === $this->applicationRole || $this->publicPageRenderViaApi) {
			return $this->apiProxy->home($request);
		}

		$user = $this->security->getUser();
		if ($user instanceof User && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return new RedirectResponse('/api/auth/mfa/challenge');
		}

		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$intranetConfig = IntranetSiteConfig::fromSite($currentSite);
		if (null !== $this->sectionAccessEvaluator) {
			$decision = $this->sectionAccessEvaluator->evaluateSiteDefault($user instanceof User ? $user : null, $currentSite);
			if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
				if ($request->hasSession()) {
					$this->targetPathStorage?->store($request->getRequestUri());
				}
				$loginUrl = $this->loginRedirectResolver?->resolveLoginUrl($currentSite) ?? '/login';

				return new RedirectResponse($loginUrl, Response::HTTP_FOUND, [
					'Cache-Control' => 'private, no-store',
					'Vary' => 'Cookie, Authorization, X-AUTH-TOKEN',
				]);
			}
			if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
				throw new AccessDeniedHttpException('You do not have access to this site.');
			}
		}

		if (!$intranetConfig->isIntranetMode()) {
			$request->attributes->set('_iikiti_edge_candidate', true);
		}
		$response = ($this->pageRendering)()->render($request, home: true);
		if ($intranetConfig->isIntranetMode()) {
			$response->headers->set('Cache-Control', 'private, no-store');
			$response->headers->set('Vary', 'Cookie, Authorization, X-AUTH-TOKEN');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
		}

		return $response;
	}
}
