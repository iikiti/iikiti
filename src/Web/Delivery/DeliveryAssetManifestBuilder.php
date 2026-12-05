<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Web\BlockEditor\Media\AssetRenderResolver;

/**
 * Builds a responsive image/media manifest for the Headless Delivery API
 * reusing AssetRenderResolver::buildAssetRecord().
 */
final readonly class DeliveryAssetManifestBuilder
{
	public function __construct(
		private AssetRenderResolver $assetRenderResolver,
	) {
	}

	/**
	 * @param list<DigitalAssetVariant> $variants
	 *
	 * @return array<string,mixed>
	 */
	public function build(AbstractDigitalAsset $asset, array $variants = []): array
	{
		$record = $this->assetRenderResolver->buildAssetRecord($asset, $variants);
		$token = is_string($record['publicToken'] ?? null) ? $record['publicToken'] : '';
		$checksum = is_string($record['checksum'] ?? null) ? substr($record['checksum'], 0, 12) : '';

		$sources = [];
		$srcsetParts = [];
		$rawVariants = is_array($record['variants'] ?? null) ? $record['variants'] : [];
		foreach ($rawVariants as $variant) {
			if (!is_array($variant) || !is_string($variant['key'] ?? null)) {
				continue;
			}
			$vChecksum = is_string($variant['checksum'] ?? null) ? substr($variant['checksum'], 0, 12) : $checksum;
			$url = sprintf('/assets/%s/%s%s', rawurlencode($token), rawurlencode($variant['key']), '' !== $vChecksum ? '?v='.$vChecksum : '');
			$width = is_int($variant['width'] ?? null) ? $variant['width'] : null;
			$height = is_int($variant['height'] ?? null) ? $variant['height'] : null;
			$sources[] = [
				'key' => $variant['key'],
				'format' => $variant['format'] ?? null,
				'mimeType' => $variant['mimeType'] ?? null,
				'width' => $width,
				'height' => $height,
				'url' => $url,
			];
			if (null !== $width && $width > 0) {
				$srcsetParts[] = sprintf('%s %dw', $url, $width);
			}
		}

		$originalUrl = '' !== $token ?
			sprintf('/assets/%s/original%s', rawurlencode($token), '' !== $checksum ? '?v='.$checksum : '') :
			null;

		return [
			'id' => $record['id'],
			'publicToken' => $token,
			'mimeType' => $record['mimeType'],
			'width' => $record['width'],
			'height' => $record['height'],
			'focalPoint' => $record['focalPoint'],
			'dominantColor' => $record['dominantColor'],
			'blurhash' => $record['blurhash'],
			'alt' => $record['defaultAlt'],
			'caption' => $record['defaultCaption'],
			'url' => $originalUrl,
			'sources' => $sources,
			'srcset' => implode(', ', $srcsetParts),
			'sizes' => '100vw',
		];
	}
}
