<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Storage\AssetStorageInterface;

/**
 * Selects a bounded raster image (`<= 1024px`, `<= 2 MB`, JPEG/PNG/WebP/GIF)
 * suitable for Vision LLM requests without sending oversized originals or
 * AVIF/SVG files that APIs commonly reject.
 */
final class AssetVisualSourceSelector
{
	private const MAX_IMAGE_BYTES = 2_097_152; // 2 MB

	/** @var list<string> */
	private const SUPPORTED_RASTER_MIMES = [
		'image/jpeg',
		'image/png',
		'image/webp',
		'image/gif',
	];

	public function __construct(
		private readonly AssetStorageInterface $storage,
		private readonly ?DigitalAssetVariantRepository $variants = null,
	) {
	}

	/**
	 * @return array{bytes:string,mimeType:string}|null
	 */
	public function selectRasterBytes(AbstractDigitalAsset $asset): ?array
	{
		[$storageKey, $mimeType] = $this->selectStorageKey($asset);
		if (null === $storageKey || null === $mimeType) {
			return null;
		}

		$local = $this->storage->materializeToLocalTemp($storageKey);
		try {
			$size = filesize($local->path);
			if (false === $size || $size <= 0 || $size > self::MAX_IMAGE_BYTES) {
				return null;
			}
			$bytes = file_get_contents($local->path);
			if (!is_string($bytes) || '' === $bytes) {
				return null;
			}

			return ['bytes' => $bytes, 'mimeType' => $mimeType];
		} finally {
			$local->cleanup();
		}
	}

	/**
	 * @return array{0:?string,1:?string}
	 */
	private function selectStorageKey(AbstractDigitalAsset $asset): array
	{
		if ($asset instanceof UploadedDigitalAsset && null !== $this->variants && null !== $asset->getId()) {
			$bestVariant = null;
			foreach ($this->variants->findByAsset($asset) as $variant) {
				$variantMime = strtolower($variant->getMimeType());
				$variantSize = (int) $variant->getSize();
				$width = $variant->getWidth() ?? 0;
				$height = $variant->getHeight() ?? 0;

				if (!in_array($variantMime, self::SUPPORTED_RASTER_MIMES, true)) {
					continue;
				}
				if ($variantSize <= 0 || $variantSize > self::MAX_IMAGE_BYTES) {
					continue;
				}
				if ($width > 1024 || $height > 1024) {
					continue;
				}
				if (null === $bestVariant || $variantSize > (int) $bestVariant->getSize()) {
					$bestVariant = $variant;
				}
			}

			if (null !== $bestVariant) {
				return [$bestVariant->getStorageKey(), strtolower($bestVariant->getMimeType())];
			}
		}

		$originalMime = strtolower($asset->getMimeType());
		if (!in_array($originalMime, self::SUPPORTED_RASTER_MIMES, true)) {
			return [null, null];
		}

		$originalSize = (int) ($asset->getSize() ?? 0);
		if ($originalSize > self::MAX_IMAGE_BYTES) {
			return [null, null];
		}

		return [$asset->getStorageKey(), $originalMime];
	}
}
