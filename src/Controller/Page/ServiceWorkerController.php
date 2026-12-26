<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\ServiceWorker\ServiceWorkerComposer;
use iikiti\CMS\ServiceWorker\ServiceWorkerCompositionResult;
use iikiti\CMS\Web\BlockEditor\PublicAssetApiProxy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the single root-scoped Service Worker at `/sw.js` and keeps
 * `/_push/sw.js` as a core-owned compatibility alias so legacy push
 * registrations continue receiving updates even after web-push is uninstalled.
 * Also exposes `/api/public/service-worker` for consumer-mode raw proxying.
 */
#[AsController]
final readonly class ServiceWorkerController
{
	public function __construct(
		private ServiceWorkerComposer $composer,
		private ?PublicAssetApiProxy $assetProxy = null,
		#[Autowire('%application_role%')]
		private string $applicationRole = 'api',
	) {
	}

	#[Route('/sw.js', name: 'service_worker', methods: ['GET', 'HEAD'], priority: 50)]
	#[Route('/_push/sw.js', name: 'service_worker_push_alias', methods: ['GET', 'HEAD'], priority: 50)]
	#[Route('/api/public/service-worker', name: 'api_public_service_worker', methods: ['GET', 'HEAD'], priority: 50)]
	public function __invoke(Request $request): Response
	{
		if ('consumer' === $this->applicationRole && '/api/public/service-worker' !== $request->getPathInfo() && null !== $this->assetProxy) {
			return $this->assetProxy->serviceWorker($request);
		}

		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site) {
			return new Response('// Service worker temporarily unavailable', Response::HTTP_SERVICE_UNAVAILABLE, [
				'Content-Type' => 'application/javascript; charset=utf-8',
				'Cache-Control' => 'no-store',
			]);
		}

		$result = $this->composer->compose($site);
		if (ServiceWorkerCompositionResult::STATE_ERROR === $result->state) {
			return new Response('// Service worker composition error', Response::HTTP_SERVICE_UNAVAILABLE, [
				'Content-Type' => 'application/javascript; charset=utf-8',
				'Cache-Control' => 'no-store',
			]);
		}

		$response = new Response($result->script, Response::HTTP_OK, [
			'Content-Type' => 'application/javascript; charset=utf-8',
			'Service-Worker-Allowed' => '/',
			'Cache-Control' => 'no-cache',
			'ETag' => $result->etag,
		]);
		$response->isNotModified($request);

		return $response;
	}
}
