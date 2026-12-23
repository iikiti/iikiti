<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Controller\Public;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Geo\GeoResolverInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;
use iikiti\Extension\GeoRouting\Service\GeoSuggestionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Edge-cache-safe client-side endpoint returning coarse visitor geo context
 * and storefront locale/currency suggestions.
 *
 * Always responds with `Cache-Control: private, no-store` and never returns
 * client IP addresses.
 */
#[RequiresPlugin(GeoRoutingBundle::PLUGIN_SLUG)]
#[Route('/_iikiti/geo')]
final class GeoPublicController extends AbstractController
{
	public function __construct(
		private readonly GeoResolverInterface $geoResolver,
		private readonly GeoSuggestionService $suggestionService,
		#[Autowire(service: 'limiter.geo_public_context')]
		private readonly RateLimiterFactory $contextLimiter,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
	) {
	}

	#[Route('/context', name: 'iikiti_geo_public_context', methods: ['GET'])]
	public function context(Request $request): JsonResponse
	{
		$site = 'consumer' !== $this->applicationRole && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ?
			SiteRegistry::getCurrent() :
			null;
		$siteKey = $site instanceof Site && null !== $site->getId() ? (string) $site->getId() : 'global';

		if (!$this->contextLimiter->create($siteKey.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$geo = $this->geoResolver->resolve($request);
		$suggestions = $this->suggestionService->suggest($site, $request, $geo);

		return $this->noStoreJson([
			'geo' => $geo->toPublicArray(),
			'suggestions' => $suggestions,
		]);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function noStoreJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($payload, $status, [
			'Cache-Control' => 'private, no-store',
			'X-Robots-Tag' => 'noindex',
		]);
	}
}
