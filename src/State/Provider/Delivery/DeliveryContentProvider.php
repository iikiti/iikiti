<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\Delivery\DeliveryContentResource;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\Delivery\DeliveryBlockTreeNormalizer;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<DeliveryContentResource>
 */
final readonly class DeliveryContentProvider implements ProviderInterface
{
	private const string POSITIVE_INT_PATTERN = '/^[1-9][0-9]{0,18}$/D';

	public function __construct(
		private DeliveryRequestContext $deliveryContext,
		private PageRepository $pages,
		private ContentObjectAccessGuard $accessGuard,
		private DeliveryBlockTreeNormalizer $normalizer,
		private ?RequestStack $requestStack = null,
	) {
	}

	/** @return DeliveryContentResource|list<DeliveryContentResource> */
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryContentResource|array
	{
		$site = $this->deliveryContext->requireSite();
		$locale = $this->deliveryContext->resolveLocale($site);
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();

		$siteId = (int) ($site->getId() ?? 0);
		if ($operation instanceof CollectionOperationInterface) {
			if ($siteId > 0) {
				$this->deliveryContext->cacheTags()->addListing($siteId, 'page');
			}
			$rawPath = $this->requestStack?->getCurrentRequest()?->query->get('path');
			$pathFilter = is_string($rawPath) && '' !== trim($rawPath) ? trim($rawPath, '/') : null;

			$items = [];
			foreach ($this->pages->findBy(['site' => (string) $siteId], null, 200) as $page) {
				if (!$this->accessGuard->isPubliclyLive($page)) {
					continue;
				}
				if (null !== $pathFilter) {
					$pagePath = trim($page->getPagePath() ?? $page->getSlug() ?? '', '/');
					if ($pagePath !== $pathFilter) {
						continue;
					}
				}
				$items[] = $this->toResource($page, $locale);
				if (count($items) >= 50) {
					break;
				}
			}

			return $items;
		}

		$id = $uriVariables['id'] ?? null;
		$idStr = is_int($id) || is_string($id) ? trim((string) $id) : '';
		if (1 !== preg_match(self::POSITIVE_INT_PATTERN, $idStr)) {
			throw new NotFoundHttpException('Content not found.');
		}
		$page = $this->pages->find($idStr);
		if (!$page instanceof Page || (string) $page->getSiteId() !== (string) $siteId || !$this->accessGuard->isPubliclyLive($page)) {
			throw new NotFoundHttpException('Content not found.');
		}

		return $this->toResource($page, $locale);
	}

	private function toResource(Page $page, ?string $locale): DeliveryContentResource
	{
		if (null !== $page->getId()) {
			$this->deliveryContext->cacheTags()->addObject($page->getId());
		}

		$rawTree = null !== $locale ? $page->getDynamicBlocksForLocale($locale, false) : null;
		$flatNodes = [];
		if (is_array($rawTree)) {
			foreach ($rawTree as $regionNodes) {
				foreach ($regionNodes as $node) {
					$flatNodes[] = $node;
				}
			}
		}

		$normalized = $this->normalizer->normalize($flatNodes, $locale);
		$availableLocales = array_map(
			static fn (LocaleTag $tag): string => $tag->getTag(),
			$page->getSupportedContentLocales() ?? [],
		);

		return new DeliveryContentResource(
			id: (string) ($page->getId() ?? ''),
			type: 'page',
			path: $page->getPagePath() ?? $page->getSlug(),
			locale: $locale,
			availableLocales: $availableLocales,
			title: $page->getTitle($locale),
			properties: [],
			blocks: $normalized['blocks'],
			included: ['assetIds' => $normalized['assetIds']],
			publishedAt: $page->getPublishAt()?->format(\DateTimeInterface::ATOM),
			updatedAt: $page->getCreatedDate()?->format(\DateTimeInterface::ATOM),
		);
	}
}
