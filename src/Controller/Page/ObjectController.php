<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetLoginRedirectResolver;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\TargetPathStorage;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\PageRendering;
use iikiti\CMS\Web\BlockEditor\PublicPageApiProxy;
use iikiti\CMS\Web\Routing\PublicContentRouteResolver;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Handles individual object pages (multi-segment `Page` trees and custom
 * content entries) rendered through the front-end block editor pipeline.
 */
#[AsController]
class ObjectController extends AppController
{
	/** @param \Closure():PageRendering $pageRendering */
	public function __construct(
		Security $security,
		ContainerInterface $container,
		#[AutowireServiceClosure(PageRendering::class)]
		private readonly \Closure $pageRendering,
		private readonly PublicContentRouteResolver $routeResolver,
		private readonly PublicPageApiProxy $apiProxy,
		private readonly MfaAuthenticationGate $mfaGate,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		#[Autowire('%public_page_render_via_api%')]
		private readonly bool $publicPageRenderViaApi = false,
		private readonly ?ContentObjectAccessGuard $accessGuard = null,
		private readonly ?TargetPathStorage $targetPathStorage = null,
		private readonly ?IntranetLoginRedirectResolver $loginRedirectResolver = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route(
		'/{path}',
		name: 'page',
		requirements: ['path' => '(?!admin(?:/|$)|api(?:/|$)|_iikiti(?:/|$)|_profiler(?:/|$)|_wdt(?:/|$)|_editor(?:/|$)|_preview(?:/|$)|_fragments(?:/|$)|_firewall(?:/|$)|plugin-assets(?:/|$)|mfa(?:/|$)|forms(?:/|$)|\.well-known(?:/|$)|favicon\.ico$|sitemap\.xml$|robots\.txt$|login(?:/|$)|logout(?:/|$)|register(?:/|$)).+'],
		methods: ['GET', 'HEAD'],
		options: ['redirect_optout' => true],
		priority: -100,
	)]
	public function page(Request $request, string $path): Response
	{
		if ('consumer' === $this->applicationRole || $this->publicPageRenderViaApi) {
			$normalized = trim($path, '/');
			if (!str_contains($normalized, '/')) {
				return $this->apiProxy->page($request, $normalized);
			}

			return $this->apiProxy->byPath($request, $normalized);
		}

		$user = $this->security->getUser();
		if ($user instanceof User && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return new RedirectResponse('/api/auth/mfa/challenge');
		}
		$authenticatedUser = $user instanceof User ? $user : null;
		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$intranetConfig = IntranetSiteConfig::fromSite($currentSite);

		$object = $this->routeResolver->resolve($path);
		if (!$object instanceof DbObject) {
			// On intranet sites, redirect unauthenticated requests for unknown/draft paths
			// uniformly to login to avoid a draft/restricted page existence oracle.
			if (null === $authenticatedUser && $intranetConfig->isIntranetMode() && $intranetConfig->requireLoginRedirect) {
				return $this->redirectToLogin($request, $currentSite);
			}
			throw new NotFoundHttpException(sprintf('Page "%s" not found.', $path));
		}

		if (null !== $this->accessGuard) {
			if ($this->accessGuard->isPublishedAt($object)) {
				$decision = $this->accessGuard->evaluateSectionAccess($authenticatedUser, $object, $currentSite);
				if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
					return $this->redirectToLogin($request, $currentSite);
				}
				if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
					throw new AccessDeniedHttpException('You do not have access to this section.');
				}
			} else {
				if (null === $authenticatedUser && $intranetConfig->isIntranetMode() && $intranetConfig->requireLoginRedirect) {
					return $this->redirectToLogin($request, $currentSite);
				}
				$this->accessGuard->assertCanViewOrNotFound($authenticatedUser, $object, $currentSite);
			}
		}

		$restricted = null !== $this->accessGuard && !$this->accessGuard->isPubliclyLive($object);
		if ($restricted) {
			$request->attributes->set('_iikiti_restricted_response', true);
		} else {
			$request->attributes->set('_iikiti_edge_candidate', true);
		}

		$response = ($this->pageRendering)()->render($request, $object);
		if ($restricted) {
			$response->headers->set('Cache-Control', 'private, no-store');
			$response->headers->set('Vary', 'Cookie, Authorization, X-AUTH-TOKEN');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
		}

		return $response;
	}

	private function redirectToLogin(Request $request, ?\iikiti\CMS\Entity\Object\Site $site): RedirectResponse
	{
		if ($request->hasSession()) {
			$this->targetPathStorage?->store($request->getRequestUri());
		}
		$loginUrl = $this->loginRedirectResolver?->resolveLoginUrl($site) ?? '/login';

		return new RedirectResponse($loginUrl, Response::HTTP_FOUND, [
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Cookie, Authorization, X-AUTH-TOKEN',
		]);
	}
}
