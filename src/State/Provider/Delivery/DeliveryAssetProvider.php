<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\Delivery\DeliveryAssetResource;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Web\Delivery\DeliveryAssetManifestBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<DeliveryAssetResource>
 */
final readonly class DeliveryAssetProvider implements ProviderInterface
{
	private const string POSITIVE_INT_PATTERN = '/^[1-9][0-9]{0,18}$/D';

	public function __construct(
		private DeliveryRequestContext $deliveryContext,
		private DigitalAssetRepository $assets,
		private DigitalAssetVariantRepository $variants,
		private DeliveryAssetManifestBuilder $manifestBuilder,
		private ContentObjectAccessGuard $accessGuard,
	) {
	}

	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryAssetResource
	{
		$site = $this->deliveryContext->requireSite();
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();

		$id = $uriVariables['id'] ?? null;
		$idStr = is_int($id) || is_string($id) ? trim((string) $id) : '';
		if (1 !== preg_match(self::POSITIVE_INT_PATTERN, $idStr)) {
			throw new NotFoundHttpException('Asset not found.');
		}

		$asset = $this->assets->find($idStr);
		if (!$asset instanceof AbstractDigitalAsset || $asset->isEffectivelyPrivate() || !$this->accessGuard->isPubliclyLive($asset)) {
			throw new NotFoundHttpException('Asset not found.');
		}
		$siteId = (string) ($site->getId() ?? '0');
		if (!in_array((string) $asset->getSiteId(), ['0', $siteId], true)) {
			throw new NotFoundHttpException('Asset not found.');
		}

		if (null !== $asset->getId()) {
			$this->deliveryContext->cacheTags()->addObject($asset->getId());
		}

		$manifest = $this->manifestBuilder->build($asset, $this->variants->findBy(['asset' => $asset]));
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
