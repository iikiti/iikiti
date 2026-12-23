<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Twig;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Geo\GeoLocation;
use iikiti\CMS\Geo\GeoResolverInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes `iikiti_geo_context()` to Twig templates for explicit server-side
 * geo access. Immediately marks the response uncacheable when invoked.
 */
final class GeoTwigExtension extends AbstractExtension
{
	public function __construct(
		private readonly GeoResolverInterface $geoResolver,
		private readonly RequestStack $requestStack,
		private readonly RequestCacheTagCollector $cacheTagCollector,
	) {
	}

	/** @return list<TwigFunction> */
	public function getFunctions(): array
	{
		return [
			new TwigFunction('iikiti_geo_context', $this->getGeoContext(...)),
		];
	}

	/**
	 * @return array{country: ?string, region: ?string, continent: ?string, isEu: bool, source: string}
	 */
	public function getGeoContext(): array
	{
		$this->cacheTagCollector->markUncacheable('twig_geo_context');
		$request = $this->requestStack->getCurrentRequest();
		if (null === $request) {
			return GeoLocation::empty()->toPublicArray();
		}

		return $this->geoResolver->resolve($request)->toPublicArray();
	}
}
