<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\MfaAuthenticationGate;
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
	) {
		parent::__construct($security, $container);
	}

	#[Route(
		'/{path}',
		name: 'page',
		requirements: ['path' => '(?!admin(?:/|$)|api(?:/|$)|_profiler(?:/|$)|_wdt(?:/|$)|_editor(?:/|$)|_preview(?:/|$)|_fragments(?:/|$)|_firewall(?:/|$)|plugin-assets(?:/|$)|mfa(?:/|$)|forms(?:/|$)|\.well-known(?:/|$)|favicon\.ico$|sitemap\.xml$|robots\.txt$|login$|logout$|register$).+'],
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
		$object = $this->routeResolver->resolve($path);
		if (!$object instanceof DbObject) {
			throw new NotFoundHttpException(sprintf('Page "%s" not found.', $path));
		}

		$this->accessGuard?->assertCanViewOrNotFound($user instanceof User ? $user : null, $object);
		$restricted = null !== $this->accessGuard && !$this->accessGuard->isPubliclyLive($object);
		if ($restricted) {
			$request->attributes->set('_iikiti_restricted_response', true);
		}

		$response = ($this->pageRendering)()->render($request, $object);
		if ($restricted) {
			$response->headers->set('Cache-Control', 'private, no-store');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
		}

		return $response;
	}
}
