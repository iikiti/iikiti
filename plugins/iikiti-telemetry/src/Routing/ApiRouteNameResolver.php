<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Routing;

use Symfony\Component\Routing\Matcher\UrlMatcherInterface;

/**
 * Resolves a BusinessApiClient URL/path to a bounded Symfony route name using a cloned
 * RequestContext with the call's HTTP method, preventing MethodNotAllowedException mismatches.
 */
final readonly class ApiRouteNameResolver
{
	public function __construct(
		private UrlMatcherInterface $matcher,
	) {
	}

	public function resolve(string $method, string $urlOrPath): string
	{
		$path = parse_url($urlOrPath, \PHP_URL_PATH);
		if (!is_string($path) || '' === $path) {
			return 'other';
		}

		$originalContext = $this->matcher->getContext();
		$cloned = clone $originalContext;
		$cloned->setMethod(strtoupper($method));

		try {
			$this->matcher->setContext($cloned);
			$matched = $this->matcher->match($path);
			$route = $matched['_route'] ?? null;

			return is_string($route) && '' !== $route ? $route : 'other';
		} catch (\Throwable) {
			return 'other';
		} finally {
			$this->matcher->setContext($originalContext);
		}
	}
}
