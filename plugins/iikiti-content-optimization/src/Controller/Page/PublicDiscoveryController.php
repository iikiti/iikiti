<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Controller\Page;

use iikiti\CMS\Web\BlockEditor\PublicPageApiProxy;
use iikiti\Extension\ContentOptimization\Service\PublicDiscoveryDocumentGenerator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class PublicDiscoveryController
{
	public function __construct(
		private PublicPageApiProxy $apiProxy,
		private PublicDiscoveryDocumentGenerator $documents,
		#[Autowire('%application_role%')]
		private string $applicationRole,
	) {
	}

	#[Route('/robots.txt', name: 'public_robots', methods: ['GET', 'HEAD'])]
	public function robots(Request $request): Response
	{
		return 'consumer' === $this->applicationRole ?
			$this->apiProxy->proxyJsonDocument($request, '/api/public/content-optimization/robots', 'text/plain; charset=UTF-8') :
			$this->response($this->documents->robots($request));
	}

	#[Route('/sitemap.xml', name: 'public_sitemap', methods: ['GET', 'HEAD'])]
	public function sitemap(Request $request): Response
	{
		return 'consumer' === $this->applicationRole ?
			$this->apiProxy->proxyJsonDocument($request, '/api/public/content-optimization/sitemap', 'application/xml; charset=UTF-8') :
			$this->response($this->documents->sitemap($request));
	}

	#[Route('/news-sitemap.xml', name: 'public_news_sitemap', methods: ['GET', 'HEAD'])]
	public function newsSitemap(Request $request): Response
	{
		return 'consumer' === $this->applicationRole ?
			$this->apiProxy->proxyJsonDocument($request, '/api/public/content-optimization/news-sitemap', 'application/xml; charset=UTF-8') :
			$this->response($this->documents->newsSitemap($request));
	}

	#[Route('/video-sitemap.xml', name: 'public_video_sitemap', methods: ['GET', 'HEAD'])]
	public function videoSitemap(Request $request): Response
	{
		return 'consumer' === $this->applicationRole ?
			$this->apiProxy->proxyJsonDocument($request, '/api/public/content-optimization/video-sitemap', 'application/xml; charset=UTF-8') :
			$this->response($this->documents->videoSitemap($request));
	}

	#[Route('/llms.txt', name: 'public_llms_txt', methods: ['GET', 'HEAD'])]
	public function llmsTxt(Request $request): Response
	{
		return 'consumer' === $this->applicationRole ?
			$this->apiProxy->proxyJsonDocument($request, '/api/public/content-optimization/llms-txt', 'text/markdown; charset=UTF-8') :
			$this->response($this->documents->llmsTxt($request));
	}

	#[Route('/llms-full.txt', name: 'public_llms_full_txt', methods: ['GET', 'HEAD'])]
	public function llmsFullTxt(Request $request): Response
	{
		if ('consumer' === $this->applicationRole) {
			$response = $this->apiProxy->proxyJsonDocument($request, '/api/public/content-optimization/llms-full-txt', 'text/markdown; charset=UTF-8');
			if (Response::HTTP_OK === $response->getStatusCode()) {
				$response->cacheControl('CDN')->setPublic()->setMaxAge(300);
			}

			return $response;
		}

		return $this->response($this->documents->llmsFullTxt($request), shortCdnTtl: true);
	}

	/** @param array{body:string,contentType:string} $document */
	private function response(array $document, bool $shortCdnTtl = false): Response
	{
		$response = new Response($document['body'], Response::HTTP_OK, [
			'Content-Type' => $document['contentType'],
			'Cache-Control' => 'public, max-age=300',
			'Vary' => 'X-Forwarded-Proto',
		]);
		if ($shortCdnTtl) {
			$response->cacheControl('CDN')->setPublic()->setMaxAge(300);
		} else {
			$response->cacheControl('CDN')->setPublic()->setMaxAge(3600)->setStaleWhileRevalidate(86400);
		}

		return $response;
	}
}
