<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Content\Preview\PreviewContextBuilder;
use iikiti\CMS\Content\Preview\PreviewLinkResolver;
use iikiti\CMS\Content\Preview\PreviewTargetRendererInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\PageRendering;
use iikiti\CMS\Web\BlockEditor\PublicPageApiProxy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public, unauthenticated endpoint for HMAC-signed shareable draft & scheduled preview links.
 */
#[AsController]
final class ContentPreviewController extends AppController
{
	/**
	 * @param \Closure():PageRendering                 $pageRendering
	 * @param iterable<PreviewTargetRendererInterface> $targetRenderers
	 */
	public function __construct(
		Security $security,
		ContainerInterface $container,
		#[AutowireServiceClosure(PageRendering::class)]
		private readonly \Closure $pageRendering,
		private readonly PreviewLinkResolver $resolver,
		private readonly PreviewContextBuilder $contextBuilder,
		private readonly PublishedContentContext $publishedContext,
		private readonly PublicPageApiProxy $apiProxy,
		#[Autowire(service: 'limiter.content_preview')]
		private readonly ?RateLimiterFactoryInterface $rateLimiter = null,
		#[AutowireIterator('iikiti.cms.preview_target_renderer')]
		private readonly iterable $targetRenderers = [],
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
		#[Autowire('%public_page_render_via_api%')]
		private readonly bool $publicPageRenderViaApi = false,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/_preview/{tokenId}', name: 'content_preview', requirements: ['tokenId' => '[a-f0-9]{32}'], methods: ['GET', 'HEAD'], priority: 50)]
	public function preview(Request $request, string $tokenId): Response
	{
		if (null !== $this->rateLimiter) {
			$limit = $this->rateLimiter->create('preview:'.($request->getClientIp() ?? 'unknown'))->consume(1);
			if (!$limit->isAccepted()) {
				throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time());
			}
		}

		$request->attributes->set('_iikiti_preview_response', true);

		if ('consumer' === $this->applicationRole || $this->publicPageRenderViaApi) {
			$response = $this->apiProxy->preview($request, $tokenId);
			$this->applySecurityHeaders($response);

			return $response;
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site) {
			throw new NotFoundHttpException('Preview link not found.');
		}

		$link = $this->resolver->resolveFromRequest($request, $tokenId, $site, countView: true);
		$previewContext = $this->contextBuilder->build($link, $site);

		$render = function () use ($request, $link, $previewContext, $site): Response {
			if ($previewContext->targetObject instanceof DbObject) {
				foreach ($this->targetRenderers as $renderer) {
					if ($renderer->supports($previewContext->objectType)) {
						return $renderer->render($request, $link, $previewContext->targetObject, $site);
					}
				}
			}

			return ($this->pageRendering)()->renderPreview($request, $previewContext);
		};

		$response = null !== $previewContext->previewAt ?
			$this->publishedContext->runAsOf($previewContext->previewAt, $render) :
			$render();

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
