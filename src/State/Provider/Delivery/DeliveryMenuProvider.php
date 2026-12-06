<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\Delivery\DeliveryMenuResource;
use iikiti\CMS\Repository\Object\NavigationMenuRepository;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\Navigation\NavigationMenuResolver;
use iikiti\CMS\Web\Navigation\ResolvedNavigationMenu;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read-only Headless Delivery provider for navigation menus.
 *
 * Always resolves menus in strict public-only mode (`user = null`,
 * `publicOnly = true`) so unpublished/restricted targets and authenticated-only
 * items are never exposed.
 *
 * @implements ProviderInterface<DeliveryMenuResource>
 */
final readonly class DeliveryMenuProvider implements ProviderInterface
{
	public function __construct(
		private DeliveryRequestContext $deliveryContext,
		private NavigationMenuRepository $menus,
		private NavigationMenuResolver $resolver,
	) {
	}

	/** @return DeliveryMenuResource|list<DeliveryMenuResource> */
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryMenuResource|array
	{
		$site = $this->deliveryContext->requireSite();
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			throw new AccessDeniedHttpException('Headless Delivery API is disabled for intranet sites.');
		}
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();
		$siteId = (int) ($site->getId() ?? 0);
		$locale = $this->deliveryContext->resolveLocale($site);

		if ($siteId > 0) {
			$this->deliveryContext->cacheTags()->addListing($siteId, 'menu');
		}

		if ($operation instanceof CollectionOperationInterface) {
			$result = [];
			$seenSlugs = [];
			foreach ($this->menus->findAvailableForSite($siteId) as $menu) {
				$menuSlug = (string) $menu->getSlug();
				if ('' !== $menuSlug && isset($seenSlugs[$menuSlug])) {
					continue;
				}
				if ('' !== $menuSlug) {
					$seenSlugs[$menuSlug] = true;
				}
				$resolved = $this->resolver->resolveMenu(
					menu: $menu,
					site: $site,
					locale: $locale,
					user: null,
					publicOnly: true,
				);
				$result[] = $this->toResource($resolved);
			}

			return $result;
		}

		if (isset($uriVariables['location']) && is_string($uriVariables['location']) && '' !== trim($uriVariables['location'])) {
			$resolved = $this->resolver->resolveByLocation(
				location: trim($uriVariables['location']),
				site: $site,
				locale: $locale,
				user: null,
				publicOnly: true,
			);
			if (!$resolved instanceof ResolvedNavigationMenu) {
				throw new NotFoundHttpException('Navigation menu not found for location.');
			}

			return $this->toResource($resolved);
		}

		$slug = $uriVariables['slug'] ?? null;
		if (!is_string($slug) || '' === trim($slug)) {
			throw new NotFoundHttpException('Navigation menu not found.');
		}

		$resolved = $this->resolver->resolveBySlug(
			slug: trim($slug),
			site: $site,
			locale: $locale,
			user: null,
			publicOnly: true,
		);
		if (!$resolved instanceof ResolvedNavigationMenu) {
			throw new NotFoundHttpException('Navigation menu not found.');
		}

		return $this->toResource($resolved);
	}

	private function toResource(ResolvedNavigationMenu $resolved): DeliveryMenuResource
	{
		foreach ($resolved->cacheTags as $tag) {
			$this->deliveryContext->cacheTags()->add($tag);
		}

		return new DeliveryMenuResource(
			slug: $resolved->slug,
			id: (string) $resolved->id,
			name: $resolved->name,
			location: $resolved->location,
			items: array_map(static fn ($item): array => $item->toArray(), $resolved->items),
		);
	}
}
