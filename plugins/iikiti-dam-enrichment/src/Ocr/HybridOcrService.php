<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Ocr;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderInterface;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Orchestrates hybrid OCR for scanned PDFs and raster images:
 * - PDFs with sufficient text layer skip OCR and return a bounded excerpt.
 * - Scanned PDFs render pages via `pdftoppm` and run either local `tesseract`
 *   or opt-in Vision LLM OCR.
 * - Raster images run local `tesseract` when `ocrMode === 'local_tesseract'`
 *   or defer to the multimodal enrichment prompt when `ocrMode === 'vision_llm'`.
 */
final class HybridOcrService
{
	private const MAX_COVER_BYTES = 2_097_152; // 2 MB

	public function __construct(
		private readonly AssetStorageInterface $storage,
		private readonly LocalTesseractOcrExtractor $localExtractor,
		private readonly VisionLlmOcrExtractor $visionExtractor,
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function extract(
		AbstractDigitalAsset $asset,
		DamEnrichmentConfig $config,
		?AiEnrichmentProviderInterface $provider = null,
		bool $allowExternalAi = true,
	): OcrResult {
		$mime = strtolower($asset->getMimeType());
		$storageKey = $asset->getStorageKey();
		if (null === $storageKey || '' === $storageKey) {
			return new OcrResult();
		}

		if ('application/pdf' === $mime) {
			return $this->extractPdf($asset, $storageKey, $config, $provider, $allowExternalAi);
		}

		if (str_starts_with($mime, 'image/')) {
			return $this->extractImage($asset, $storageKey, $config);
		}

		return new OcrResult();
	}

	private function extractPdf(
		AbstractDigitalAsset $asset,
		string $storageKey,
		DamEnrichmentConfig $config,
		?AiEnrichmentProviderInterface $provider,
		bool $allowExternalAi,
	): OcrResult {
		$local = $this->storage->materializeToLocalTemp($storageKey);
		$renderedDir = null;

		try {
			$existingText = trim($asset->getExtractedText());
			if ('' === $existingText) {
				try {
					$existingText = $this->localExtractor->extractPdfTextLayer($local->path, $config->ocrMaxPages, $config->maxOcrBytes);
				} catch (\Throwable $exception) {
					$this->logger->warning('pdftotext extraction failed during DAM enrichment: '.$exception->getMessage());
					$existingText = '';
				}
			}

			$nonWhitespaceLen = mb_strlen(preg_replace('/\s+/u', '', $existingText) ?? $existingText, 'UTF-8');
			if ($nonWhitespaceLen >= $config->scannedPdfMinChars) {
				$coverBytes = null;
				$coverMime = null;
				try {
					$rendered = $this->localExtractor->renderPdfPages($local->path, 1);
					$renderedDir = $rendered['tempDir'];
					[$coverBytes, $coverMime] = $this->readCoverPage($rendered['pages']);
				} catch (\Throwable $exception) {
					$this->logger->warning('PDF cover rendering failed cleanly: '.$exception->getMessage());
				}

				return new OcrResult(
					engine: OcrResult::ENGINE_NONE,
					ocrText: null,
					textExcerpt: mb_substr($existingText, 0, 4000, 'UTF-8'),
					coverImageBytes: $coverBytes,
					coverImageMimeType: $coverMime,
				);
			}

			$rendered = $this->localExtractor->renderPdfPages($local->path, $config->ocrMaxPages);
			$renderedDir = $rendered['tempDir'];
			$pages = $rendered['pages'];

			[$coverBytes, $coverMime] = $this->readCoverPage($pages);

			if ([] === $pages || DamEnrichmentConfig::OCR_MODE_DISABLED === $config->ocrMode) {
				return new OcrResult(
					engine: OcrResult::ENGINE_NONE,
					ocrText: null,
					textExcerpt: '' !== $existingText ? mb_substr($existingText, 0, 4000, 'UTF-8') : null,
					coverImageBytes: $coverBytes,
					coverImageMimeType: $coverMime,
				);
			}

			if (DamEnrichmentConfig::OCR_MODE_VISION_LLM === $config->ocrMode && $allowExternalAi && null !== $provider) {
				$ocrText = $this->visionExtractor->ocrPages($pages, $provider, $config);

				return new OcrResult(
					engine: '' !== $ocrText ? OcrResult::ENGINE_VISION_LLM : OcrResult::ENGINE_NONE,
					ocrText: '' !== $ocrText ? $ocrText : null,
					textExcerpt: '' !== $ocrText ? mb_substr($ocrText, 0, 4000, 'UTF-8') : null,
					coverImageBytes: $coverBytes,
					coverImageMimeType: $coverMime,
				);
			}

			$canLocalOcr = !$asset->isEffectivelyPrivate() || $config->allowLocalOcrOnPrivateAssets;
			if (DamEnrichmentConfig::OCR_MODE_LOCAL_TESSERACT === $config->ocrMode && $canLocalOcr) {
				$ocrText = $this->localExtractor->ocrPages($pages, $config->tesseractLanguages, $config->maxOcrBytes);

				return new OcrResult(
					engine: '' !== $ocrText ? OcrResult::ENGINE_LOCAL_TESSERACT : OcrResult::ENGINE_NONE,
					ocrText: '' !== $ocrText ? $ocrText : null,
					textExcerpt: '' !== $ocrText ? mb_substr($ocrText, 0, 4000, 'UTF-8') : null,
					coverImageBytes: $coverBytes,
					coverImageMimeType: $coverMime,
				);
			}

			return new OcrResult(
				engine: OcrResult::ENGINE_NONE,
				coverImageBytes: $coverBytes,
				coverImageMimeType: $coverMime,
			);
		} catch (\Throwable $exception) {
			$this->logger->warning('PDF hybrid OCR failed cleanly: '.$exception->getMessage(), [
				'asset_id' => $asset->getId(),
			]);

			return new OcrResult();
		} finally {
			if (null !== $renderedDir) {
				$this->localExtractor->cleanupDirectory($renderedDir);
			}
			$local->cleanup();
		}
	}

	private function extractImage(AbstractDigitalAsset $asset, string $storageKey, DamEnrichmentConfig $config): OcrResult
	{
		if (!$config->ocrImagesEnabled || DamEnrichmentConfig::OCR_MODE_LOCAL_TESSERACT !== $config->ocrMode) {
			return new OcrResult();
		}
		if ($asset->isEffectivelyPrivate() && !$config->allowLocalOcrOnPrivateAssets) {
			return new OcrResult();
		}

		$local = $this->storage->materializeToLocalTemp($storageKey);
		try {
			$raw = $this->localExtractor->ocrImageFile($local->path, $config->tesseractLanguages);
			$bounded = '' !== $raw ? mb_strcut($raw, 0, $config->maxOcrBytes, 'UTF-8') : '';

			return new OcrResult(
				engine: '' !== $bounded ? OcrResult::ENGINE_LOCAL_TESSERACT : OcrResult::ENGINE_NONE,
				ocrText: '' !== $bounded ? $bounded : null,
				textExcerpt: '' !== $bounded ? mb_substr($bounded, 0, 4000, 'UTF-8') : null,
			);
		} catch (\Throwable $exception) {
			$this->logger->warning('Image local OCR failed cleanly: '.$exception->getMessage(), [
				'asset_id' => $asset->getId(),
			]);

			return new OcrResult();
		} finally {
			$local->cleanup();
		}
	}

	/**
	 * @param list<string> $pages
	 *
	 * @return array{0:?string,1:?string}
	 */
	private function readCoverPage(array $pages): array
	{
		$first = $pages[0] ?? null;
		if (null === $first || !is_file($first)) {
			return [null, null];
		}
		$size = filesize($first);
		if (false === $size || $size <= 0 || $size > self::MAX_COVER_BYTES) {
			return [null, null];
		}
		$bytes = file_get_contents($first);
		if (!is_string($bytes) || '' === $bytes) {
			return [null, null];
		}

		return [$bytes, 'image/png'];
	}
}
