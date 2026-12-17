<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\PluginMarketplaceItem;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Marketplace\PluginMarketplaceCatalogService;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Provides merged remote + local marketplace catalog listings for global administrators.
 *
 * @implements ProviderInterface<PluginMarketplaceItem>
 */
#[AutoconfigureTag('api_platform.state_provider')]
final readonly class PluginMarketplaceProvider implements ProviderInterface
{
	public function __construct(
		private PluginMarketplaceCatalogService $catalogService,
		private RequestStack $requestStack,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): PluginMarketplaceItem
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators can browse the plugin marketplace.');
		}

		$request = $this->requestStack->getCurrentRequest();
		$rawStoreUrl = $request?->query->getString('storeUrl', '') ?? '';
		$storeUrl = '' !== $rawStoreUrl ? $rawStoreUrl : null;

		$slug = $uriVariables['slug'] ?? null;
		if (null !== $slug) {
			$item = $this->catalogService->getItem((string) $slug, $storeUrl);
			if (null === $item) {
				throw new NotFoundHttpException(sprintf('Marketplace item "%s" was not found.', (string) $slug));
			}

			return new PluginMarketplaceItem(item: $item);
		}

		$result = $this->catalogService->getCatalog([
			'q' => $request?->query->getString('q', '') ?? '',
			'kind' => $request?->query->getString('kind', 'all') ?? 'all',
			'category' => $request?->query->getString('category', '') ?? '',
			'status' => $request?->query->getString('status', 'all') ?? 'all',
			'page' => $request?->query->getInt('page', 1) ?? 1,
			'itemsPerPage' => $request?->query->getInt('itemsPerPage', 24) ?? 24,
			'storeUrl' => $storeUrl,
		]);

		return new PluginMarketplaceItem(
			items: $result['items'],
			meta: $result['meta'],
		);
	}
}
