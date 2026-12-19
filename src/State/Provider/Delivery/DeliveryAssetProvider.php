<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\Delivery\DeliveryAssetResource;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Web\Delivery\DeliveryAssetManifestBuilder;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<DeliveryAssetResource>
 */
final readonly class DeliveryAssetProvider implements ProviderInterface
{
	private const string POSITIVE_INT_PATTERN = '/^[1-9][0-9]{0,18}$/D';
	private const int MAX_BATCH_IDS = 50;

	public function __construct(
		private DeliveryRequestContext $deliveryContext,
		private DigitalAssetRepository $assets,
		private DigitalAssetVariantRepository $variants,
		private DeliveryAssetManifestBuilder $manifestBuilder,
		private ContentObjectAccessGuard $accessGuard,
		private ?RequestStack $requestStack = null,
	) {
	}

	/** @return DeliveryAssetResource|list<DeliveryAssetResource> */
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryAssetResource|array
	{
		$site = $this->deliveryContext->requireSite();
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();
		$siteId = (string) ($site->getId() ?? '0');

		if ($operation instanceof CollectionOperationInterface) {
			return $this->provideBatch($siteId);
		}

		$id = $uriVariables['id'] ?? null;
		$idStr = is_int($id) || is_string($id) ? trim((string) $id) : '';
		if (1 !== preg_match(self::POSITIVE_INT_PATTERN, $idStr)) {
			throw new NotFoundHttpException('Asset not found.');
		}

		$asset = $this->assets->find($idStr);
		if (!$asset instanceof AbstractDigitalAsset || $asset->isEffectivelyPrivate() || !$this->accessGuard->isPubliclyLive($asset)) {
			throw new NotFoundHttpException('Asset not found.');
		}
		if (!in_array((string) $asset->getSiteId(), ['0', $siteId], true)) {
			throw new NotFoundHttpException('Asset not found.');
		}

		if (null !== $asset->getId()) {
			$this->deliveryContext->cacheTags()->addObject($asset->getId());
		}

		return $this->toResource($asset, $this->variants->findBy(['asset' => $asset]));
	}

	/** @return list<DeliveryAssetResource> */
	private function provideBatch(string $siteId): array
	{
		$rawIds = $this->requestStack?->getCurrentRequest()?->query->get('ids');
		if (!is_string($rawIds) || '' === trim($rawIds)) {
			return [];
		}

		$ids = [];
		foreach (explode(',', $rawIds) as $part) {
			$trimmed = trim($part);
			if ('' === $trimmed) {
				continue;
			}
			if (1 !== preg_match(self::POSITIVE_INT_PATTERN, $trimmed)) {
				throw new BadRequestHttpException('Asset ids must be comma-separated positive integers.');
			}
			$ids[(int) $trimmed] = (int) $trimmed;
			if (count($ids) > self::MAX_BATCH_IDS) {
				throw new BadRequestHttpException(sprintf('Maximum of %d asset ids per batch request.', self::MAX_BATCH_IDS));
			}
		}

		if ([] === $ids) {
			return [];
		}

		$loaded = $this->assets->findBy(['id' => array_values($ids)]);
		$visible = [];
		$visibleIds = [];
		foreach ($loaded as $asset) {
			if ($asset->isEffectivelyPrivate() || !$this->accessGuard->isPubliclyLive($asset)) {
				continue;
			}
			if (!in_array((string) $asset->getSiteId(), ['0', $siteId], true)) {
				continue;
			}
			$assetId = $asset->getId();
			if (null === $assetId) {
				continue;
			}
			$visible[(int) $assetId] = $asset;
			$visibleIds[] = (int) $assetId;
			$this->deliveryContext->cacheTags()->addObject($assetId);
		}

		if ([] === $visibleIds) {
			return [];
		}

		$variantsByAsset = [];
		foreach ($this->variants->findByAssetIds($visibleIds) as $variant) {
			$ownerId = $variant->getAsset()->getId();
			if (null !== $ownerId) {
				$variantsByAsset[(int) $ownerId][] = $variant;
			}
		}

		$resources = [];
		foreach ($ids as $requestedId) {
			if (!isset($visible[$requestedId])) {
				continue;
			}
			$resources[] = $this->toResource($visible[$requestedId], $variantsByAsset[$requestedId] ?? []);
		}

		return $resources;
	}

	/** @param list<DigitalAssetVariant> $variants */
	private function toResource(AbstractDigitalAsset $asset, array $variants): DeliveryAssetResource
	{
		$manifest = $this->manifestBuilder->build($asset, $variants);
		$rawSources = is_array($manifest['sources'] ?? null) ? $manifest['sources'] : [];
		/** @var list<array<string,mixed>> $sources */
		$sources = array_values(array_filter($rawSources, 'is_array'));

		return new DeliveryAssetResource(
			id: (string) ($manifest['id'] ?? ''),
			publicToken: is_string($manifest['publicToken'] ?? null) ? $manifest['publicToken'] : '',
			mimeType: is_string($manifest['mimeType'] ?? null) ? $manifest['mimeType'] : null,
			width: is_int($manifest['width'] ?? null) ? $manifest['width'] : null,
			height: is_int($manifest['height'] ?? null) ? $manifest['height'] : null,
			focalPoint: is_array($manifest['focalPoint'] ?? null) ? $manifest['focalPoint'] : [],
			dominantColor: is_string($manifest['dominantColor'] ?? null) ? $manifest['dominantColor'] : null,
			blurhash: is_string($manifest['blurhash'] ?? null) ? $manifest['blurhash'] : null,
			alt: is_string($manifest['alt'] ?? null) ? $manifest['alt'] : null,
			caption: is_string($manifest['caption'] ?? null) ? $manifest['caption'] : null,
			url: is_string($manifest['url'] ?? null) ? $manifest['url'] : null,
			sources: $sources,
			srcset: is_string($manifest['srcset'] ?? null) ? $manifest['srcset'] : '',
			sizes: is_string($manifest['sizes'] ?? null) ? $manifest['sizes'] : '100vw',
		);
	}
}
