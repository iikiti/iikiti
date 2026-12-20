<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Event\Subscriber\EdgeCacheResponseSubscriber;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Value\LocaleTag;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shared request-context helper for Headless Delivery API state providers.
 */
final readonly class DeliveryRequestContext
{
	/**
	 * Edge-cacheable query parameters for anonymous REST delivery responses.
	 * High-cardinality filter/pagination params (`term`, `updatedSince`, `cursor`)
	 * are intentionally excluded to prevent shared CDN cache poisoning; they are
	 * still supported on uncached origin requests.
	 */
	private const array ALLOWED_QUERY_PARAMS = ['locale', 'path', 'type', 'parent', 'limit', 'include', 'preserveUserTokens'];

	public function __construct(
		private RequestStack $requestStack,
		private Security $security,
		private RequestCacheTagCollector $cacheTags,
	) {
	}

	public function requireSite(): Site
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('Site context is unavailable.');
		}

		$site = SiteRegistry::getCurrent();
		if (null !== $site->getId()) {
			$this->cacheTags->addSite($site->getId());
		}

		return $site;
	}

	public function resolveLocale(Site $site): ?string
	{
		$request = $this->requestStack->getCurrentRequest();
		$raw = $request?->query->get('locale');
		$supported = array_map(
			static fn (LocaleTag $tag): string => $tag->getTag(),
			$site->getSupportedContentLocales() ?? [],
		);

		if (is_string($raw) && '' !== trim($raw)) {
			try {
				$parsed = LocaleTag::tryFromString(trim($raw));
			} catch (\InvalidArgumentException) {
				$parsed = null;
			}
			if (null === $parsed || ([] !== $supported && !in_array($parsed->getTag(), $supported, true))) {
				throw new BadRequestHttpException('Unsupported or invalid locale parameter.');
			}

			return $parsed->getTag();
		}

		return $site->getDefaultLocale()?->getTag() ?? ($supported[0] ?? null);
	}

	/**
	 * Marks anonymous REST delivery requests as edge-cacheable candidates with
	 * the allowlisted query parameters. Token-authenticated and GraphQL requests
	 * are never marked cacheable.
	 */
	public function markEdgeCandidateIfAnonymousRest(): void
	{
		$request = $this->requestStack->getCurrentRequest();
		if (null === $request) {
			return;
		}
		if (null !== $this->security->getUser()) {
			return;
		}
		if (!str_starts_with($request->getPathInfo(), '/api/delivery/v1/')) {
			return;
		}

		$request->attributes->set(EdgeCacheResponseSubscriber::CANDIDATE_ATTRIBUTE, true);
		$request->attributes->set(EdgeCacheResponseSubscriber::ALLOWED_QUERY_PARAMS_ATTRIBUTE, self::ALLOWED_QUERY_PARAMS);
	}

	public function cacheTags(): RequestCacheTagCollector
	{
		return $this->cacheTags;
	}
}
