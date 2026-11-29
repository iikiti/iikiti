<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Processor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\AssetWorkflowDefinition;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Service\DigitalAssetProcessorInterface;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Vision\ImageCaptionerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Opt-in DAM image captioning processor (`semantic_image_caption`).
 *
 * Disabled by default: returns immediately unless the plugin is active AND
 * `visionCaptioningEnabled === true`, and skips private/expired assets unless
 * `captionPrivateAssets === true`.
 */
final class VisualCaptionAssetProcessor implements DigitalAssetProcessorInterface
{
	public const PROPERTY_NAME = 'ai_visual_caption';
	private const MAX_IMAGE_BYTES = 2_097_152; // 2 MB

	/** @var list<string> */
	private const SUPPORTED_RASTER_MIMES = [
		'image/jpeg',
		'image/png',
		'image/webp',
		'image/gif',
	];

	/**
	 * @param iterable<ImageCaptionerInterface> $captioners
	 */
	public function __construct(
		private readonly AssetStorageInterface $storage,
		private readonly EntityManagerInterface $entityManager,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		#[AutowireIterator('iikiti.semantic_search.image_captioner')]
		private readonly iterable $captioners = [],
		private readonly ?DigitalAssetVariantRepository $variants = null,
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function getKey(): string
	{
		return 'semantic_image_caption';
	}

	public function supportsMimePattern(string $mimePattern): bool
	{
		return 'image/*' === $mimePattern || in_array(strtolower($mimePattern), self::SUPPORTED_RASTER_MIMES, true);
	}

	public function process(AbstractDigitalAsset $asset, AssetWorkflowDefinition $workflow): void
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->visionCaptioningEnabled || !$config->isConfigured() || !$config->isEndpointAllowed()) {
			return;
		}

		if ($asset->isEffectivelyPrivate() && !$config->captionPrivateAssets) {
			return;
		}

		[$storageKey, $mimeType] = $this->selectSourceFile($asset);
		if (null === $storageKey || null === $mimeType) {
			return;
		}

		$captioner = $this->resolveCaptioner($config->provider);
		if (null === $captioner) {
			return;
		}

		$local = $this->storage->materializeToLocalTemp($storageKey);
		try {
			$size = filesize($local->path);
			if (false === $size || $size <= 0 || $size > self::MAX_IMAGE_BYTES) {
				return;
			}

			$bytes = file_get_contents($local->path);
			if (!is_string($bytes) || '' === $bytes) {
				return;
			}

			$caption = $captioner->caption($bytes, $mimeType, $config);
			if (null === $caption || '' === trim($caption)) {
				return;
			}

			$asset->setProperty(self::PROPERTY_NAME, trim($caption));
			$this->entityManager->flush();
		} catch (\Throwable $exception) {
			$this->logger->warning('Opt-in DAM visual captioning failed cleanly: '.$exception->getMessage(), [
				'asset_id' => $asset->getId(),
			]);
		} finally {
			$local->cleanup();
		}
	}

	/**
	 * Prefer a generated raster thumbnail variant (<= 1024px, <= 2 MB) over the
	 * original file; skip AVIF/SVG variants that vision APIs commonly reject.
	 *
	 * @return array{0:?string,1:?string}
	 */
	private function selectSourceFile(AbstractDigitalAsset $asset): array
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
				if (null === $bestVariant || $variantSize < (int) $bestVariant->getSize()) {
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

	private function resolveCaptioner(string $provider): ?ImageCaptionerInterface
	{
		foreach ($this->captioners as $captioner) {
			if ($captioner->supportsProvider($provider)) {
				return $captioner;
			}
		}

		return null;
	}
}
