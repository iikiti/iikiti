<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Service;

use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRecipe;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRenderer;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Service\AssetStreamResponseFactory;
use iikiti\CMS\Storage\AssetStorageInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Process\Process;

/**
 * Renders watermarked previews and preset sizes on demand via core
 * {@see ImageEditRenderer} (ImageMagick CLI) with strict preset allowlisting,
 * explicit coder prefixes, pixel-bomb validation, per-key stampede locking,
 * fail-closed watermarking, and streaming delivery with non-cacheable headers.
 */
final readonly class BrandDerivativeRenderer
{
	/** @var array<string, string> */
	private const MIME_TO_CODER = [
		'image/jpeg' => 'jpeg',
		'image/png' => 'png',
		'image/gif' => 'gif',
		'image/webp' => 'webp',
		'image/avif' => 'avif',
	];

	public function __construct(
		private AssetStorageInterface $storage,
		private AssetStreamResponseFactory $streamFactory,
		private ImageEditRenderer $imageEditRenderer,
		private LockFactory $lockFactory,
	) {
	}

	/**
	 * Resolves a requested preset key strictly against the allowed preset list.
	 *
	 * @param list<array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int}> $availablePresets
	 * @param list<string>|null                                                                                    $allowedKeys
	 *
	 * @return array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int}|null
	 */
	public function resolveAllowedPreset(string $presetKey, array $availablePresets, ?array $allowedKeys = null): ?array
	{
		if (null !== $allowedKeys && !in_array($presetKey, $allowedKeys, true)) {
			return null;
		}

		foreach ($availablePresets as $preset) {
			if ($preset['key'] === $presetKey) {
				return $preset;
			}
		}

		return null;
	}

	/**
	 * @param array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int} $preset
	 * @param array<string, mixed>|null                                                                      $watermarkConfig
	 */
	public function createAssetResponse(
		Request $request,
		AbstractDigitalAsset $asset,
		int $siteId,
		array $preset,
		bool $watermarkEnabled,
		?array $watermarkConfig,
		bool $asDownload,
	): Response {
		$mime = $asset->getMimeType();
		$isRaster = in_array($mime, ImageEditRenderer::ALLOWED_RASTER_MIME_TYPES, true);
		$wantsOriginal = 'original' === $preset['format'] && !$watermarkEnabled;

		$sourceStorageKey = $asset->getStorageKey();
		$filename = $asset->getOriginalName() ?? 'asset';
		$visibility = $asset->getVisibility();
		$sourceSize = $asset->getSize();
		$knownSize = null !== $sourceSize ? (int) $sourceSize : null;

		if (!$isRaster || $wantsOriginal) {
			if (!$asDownload) {
				// Fail closed: /preview must never stream original bytes or bypass download/watermark controls.
				return $this->applySecurityHeaders(new Response('Original asset preview is not permitted.', Response::HTTP_FORBIDDEN));
			}
			if (null === $sourceStorageKey || '' === $sourceStorageKey) {
				return $this->applySecurityHeaders(new Response('Asset unavailable.', Response::HTTP_NOT_FOUND));
			}

			$response = $this->streamFactory->createResponse(
				request: $request,
				storageKey: $sourceStorageKey,
				mimeType: $mime,
				filename: $filename,
				visibility: $visibility,
				checksum: $asset->getChecksum(),
				knownSize: $knownSize,
				forcedDisposition: ($asDownload || !$isRaster) ? 'attachment' : 'inline',
				isSigned: true,
				allowRedirect: false,
			);

			return $this->applySecurityHeaders($response);
		}

		$storageKey = $this->renderOrGetCachedKey($asset, $siteId, $preset, $watermarkEnabled, $watermarkConfig);
		if (null === $storageKey) {
			// Fail closed: NEVER fall back to unwatermarked original when watermarking is required
			// or when serving a /preview response.
			if ($watermarkEnabled || !$asDownload) {
				return $this->applySecurityHeaders(new Response('Derivative temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE));
			}
			if (null === $sourceStorageKey || '' === $sourceStorageKey) {
				return $this->applySecurityHeaders(new Response('Derivative unavailable.', Response::HTTP_NOT_FOUND));
			}

			$fallback = $this->streamFactory->createResponse(
				request: $request,
				storageKey: $sourceStorageKey,
				mimeType: $mime,
				filename: $filename,
				visibility: $visibility,
				checksum: $asset->getChecksum(),
				knownSize: $knownSize,
				forcedDisposition: $asDownload ? 'attachment' : 'inline',
				isSigned: true,
				allowRedirect: false,
			);

			return $this->applySecurityHeaders($fallback);
		}

		$format = 'original' === $preset['format'] ? 'png' : $preset['format'];
		$outMime = match ($format) {
			'jpg', 'jpeg' => 'image/jpeg',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
			'gif' => 'image/gif',
			default => 'image/png',
		};
		$safeKey = (string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', $preset['key']);
		$baseName = pathinfo($filename, \PATHINFO_FILENAME);
		$safeBase = (string) preg_replace('/[^a-zA-Z0-9._-]+/', '-', $baseName);
		$outFilename = sprintf('%s-%s.%s', '' !== $safeBase ? $safeBase : 'asset', $safeKey, $format);

		$response = $this->streamFactory->createResponse(
			request: $request,
			storageKey: $storageKey,
			mimeType: $outMime,
			filename: $outFilename,
			visibility: 'private',
			checksum: hash('sha256', $storageKey),
			forcedDisposition: $asDownload ? 'attachment' : 'inline',
			isSigned: true,
			allowRedirect: false,
		);

		return $this->applySecurityHeaders($response);
	}

	/**
	 * @param array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int} $preset
	 * @param array<string, mixed>|null                                                                      $watermarkConfig
	 */
	public function buildCacheKey(
		AbstractDigitalAsset $asset,
		int $siteId,
		array $preset,
		bool $watermarkEnabled,
		?array $watermarkConfig,
	): string {
		$format = 'original' === $preset['format'] ? 'png' : $preset['format'];
		$payload = implode('|', [
			(string) ($asset->getId() ?? 0),
			$asset->getChecksum() ?? '',
			(string) $asset->getCurrentVersion(),
			$preset['key'],
			$watermarkEnabled ? 'wm1:'.json_encode($watermarkConfig ?? []) : 'wm0',
		]);

		return sprintf('brand-portal/derivatives/%d/%s.%s', $siteId, hash('sha256', $payload), $format);
	}

	/**
	 * @param array{key: string, label: string, maxWidth: int, maxHeight: int, format: string, quality: int} $preset
	 * @param array<string, mixed>|null                                                                      $watermarkConfig
	 */
	private function renderOrGetCachedKey(
		AbstractDigitalAsset $asset,
		int $siteId,
		array $preset,
		bool $watermarkEnabled,
		?array $watermarkConfig,
	): ?string {
		$srcW = $asset->getWidth() ?? 1200;
		$srcH = $asset->getHeight() ?? 1200;
		if (
			$srcW < 1 || $srcH < 1 ||
			$srcW > ImageEditRenderer::MAX_SOURCE_DIMENSION ||
			$srcH > ImageEditRenderer::MAX_SOURCE_DIMENSION ||
			($srcW * $srcH) > ImageEditRenderer::MAX_SOURCE_PIXELS
		) {
			return null;
		}

		$coder = self::MIME_TO_CODER[$asset->getMimeType()] ?? null;
		if (null === $coder) {
			return null;
		}

		$cacheKey = $this->buildCacheKey($asset, $siteId, $preset, $watermarkEnabled, $watermarkConfig);
		if ($this->storage->exists($cacheKey)) {
			return $cacheKey;
		}

		$lock = $this->lockFactory->createLock('brand_portal_deriv_'.hash('sha256', $cacheKey), 30.0);
		if (!$lock->acquire(true)) {
			return null;
		}

		try {
			/** @var bool $existsAfterLock */
			$existsAfterLock = $this->storage->exists($cacheKey);
			if ($existsAfterLock) {
				return $cacheKey;
			}

			$sourceKey = $asset->getStorageKey();
			if (null === $sourceKey || '' === $sourceKey) {
				return null;
			}

			$tmpDir = sys_get_temp_dir().'/iikiti-bp-'.bin2hex(random_bytes(8));
			if (!mkdir($tmpDir, 0o700, true) && !is_dir($tmpDir)) {
				return null;
			}

			try {
				$rawFormat = 'original' === $preset['format'] ? 'png' : $preset['format'];
				$targetFormat = match ($rawFormat) {
					'jpg', 'jpeg' => 'jpg',
					'webp' => 'webp',
					'avif' => 'avif',
					default => 'png',
				};
				$recipeFormat = 'jpg' === $targetFormat ? 'jpeg' : $targetFormat;

				$srcPath = $tmpDir.'/src';
				$outPath = $tmpDir.'/out.'.$targetFormat;

				$srcStream = $this->storage->readStream($sourceKey);
				if (!is_resource($srcStream)) {
					return null;
				}
				$dstHandle = fopen($srcPath, 'wb');
				if (false === $dstHandle) {
					fclose($srcStream);

					return null;
				}
				try {
					stream_copy_to_stream($srcStream, $dstHandle);
				} finally {
					fclose($dstHandle);
					fclose($srcStream);
				}

				$watermark = null;
				if ($watermarkEnabled) {
					// Pass RAW unescaped text — ImageEditRenderer::buildCommand() handles % and @ escaping.
					$text = is_array($watermarkConfig) && is_string($watermarkConfig['text'] ?? null) && '' !== trim($watermarkConfig['text']) ?
						trim($watermarkConfig['text']) :
						'CONFIDENTIAL';
					$opacityRaw = is_array($watermarkConfig) && is_numeric($watermarkConfig['opacity'] ?? null) ? (float) $watermarkConfig['opacity'] : 0.25;
					$scaleRaw = is_array($watermarkConfig) && is_numeric($watermarkConfig['scale'] ?? null) ? (float) $watermarkConfig['scale'] : 0.25;
					$marginRaw = is_array($watermarkConfig) && is_numeric($watermarkConfig['margin'] ?? null) ? (float) $watermarkConfig['margin'] : 0.04;
					$watermark = [
						'type' => 'text',
						'text' => $text,
						'position' => is_array($watermarkConfig) && is_string($watermarkConfig['position'] ?? null) ? $watermarkConfig['position'] : 'tile',
						'opacity' => max(0.05, min(1.0, is_finite($opacityRaw) ? $opacityRaw : 0.25)),
						'scale' => max(0.05, min(0.8, is_finite($scaleRaw) ? $scaleRaw : 0.25)),
						'margin' => max(0.0, min(0.25, is_finite($marginRaw) ? $marginRaw : 0.04)),
						'color' => '#ffffff',
					];
				}

				$recipe = new ImageEditRecipe(
					watermark: $watermark,
					output: [
						'format' => $recipeFormat,
						'quality' => max(40, min(100, $preset['quality'])),
						'maxWidth' => max(64, min(ImageEditRenderer::MAX_OUTPUT_DIMENSION, $preset['maxWidth'])),
						'maxHeight' => max(64, min(ImageEditRenderer::MAX_OUTPUT_DIMENSION, $preset['maxHeight'])),
					],
				);

				$cmd = $this->imageEditRenderer->buildCommand($coder.':'.$srcPath, $outPath, $srcW, $srcH, $targetFormat, $recipe);

				$process = new Process($cmd);
				$process->setTimeout(30);
				$process->run();

				if (!$process->isSuccessful() || !is_file($outPath)) {
					return null;
				}

				$outStream = fopen($outPath, 'rb');
				if (false === $outStream) {
					return null;
				}
				try {
					$this->storage->writeStream($cacheKey, $outStream);
				} finally {
					fclose($outStream);
				}

				return $cacheKey;
			} finally {
				$files = glob($tmpDir.'/*');
				if (is_array($files)) {
					foreach ($files as $file) {
						@unlink($file);
					}
				}
				@rmdir($tmpDir);
			}
		} finally {
			$lock->release();
		}
	}

	private function applySecurityHeaders(Response $response): Response
	{
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$response->headers->set('Referrer-Policy', 'no-referrer');

		return $response;
	}
}
