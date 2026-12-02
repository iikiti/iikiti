<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Processor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\AssetWorkflowDefinition;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Service\DigitalAssetProcessorInterface;
use iikiti\Extension\DamEnrichment\Ocr\HybridOcrService;
use iikiti\Extension\DamEnrichment\Ocr\OcrResult;
use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderRegistry;
use iikiti\Extension\DamEnrichment\Provider\EnrichmentInput;
use iikiti\Extension\DamEnrichment\Service\AssetVisualSourceSelector;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentProposalManager;
use iikiti\Extension\DamEnrichment\Service\TargetLocaleResolver;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Opt-in DAM enrichment processor (`ai_dam_enrichment`) that generates
 * localized WCAG 2.2 alt text, descriptions, tags, and hybrid OCR, staging
 * every result as a reviewable proposal in the Workflow Task Inbox.
 */
final class AiDamEnrichmentProcessor implements DigitalAssetProcessorInterface
{
	public const KEY = 'ai_dam_enrichment';

	/** @var list<string> */
	private const SUPPORTED_MIMES = [
		'application/pdf',
		'image/jpeg',
		'image/png',
		'image/webp',
		'image/gif',
		'image/avif',
	];

	public function __construct(
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly TargetLocaleResolver $localeResolver,
		private readonly AssetVisualSourceSelector $visualSelector,
		private readonly HybridOcrService $ocrService,
		private readonly AiEnrichmentProviderRegistry $providerRegistry,
		private readonly DamEnrichmentProposalManager $proposalManager,
		private readonly EntityManagerInterface $entityManager,
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function supportsMimePattern(string $mimePattern): bool
	{
		$normalized = strtolower(trim($mimePattern));

		return 'image/*' === $normalized ||
			in_array($normalized, self::SUPPORTED_MIMES, true);
	}

	public function process(AbstractDigitalAsset $asset, AssetWorkflowDefinition $workflow): void
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(DamEnrichmentConfig::PLUGIN_SLUG, $application)) {
			return;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->enabled) {
			return;
		}

		$mime = strtolower($asset->getMimeType());
		if (!in_array($mime, self::SUPPORTED_MIMES, true)) {
			return;
		}

		$allowExternalAi = !$asset->isEffectivelyPrivate() || $config->enrichPrivateAssets;
		$provider = $allowExternalAi && $config->isConfigured() && $config->isEndpointAllowed() ?
			$this->providerRegistry->resolve($config->provider) :
			null;

		try {
			$ocrResult = $this->ocrService->extract($asset, $config, $provider, $allowExternalAi);

			// If external AI is blocked (e.g. private asset with enrichPrivateAssets=false),
			// still persist local OCR extracted_text when available without leaking bytes.
			if (null === $provider) {
				if (null !== $ocrResult->ocrText && '' !== trim($ocrResult->ocrText) && '' === trim($asset->getExtractedText())) {
					$asset->setExtractedText(trim($ocrResult->ocrText));
					$this->entityManager->flush();
				}

				return;
			}

			$imageBytes = null;
			$imageMime = null;
			if (str_starts_with($mime, 'image/')) {
				$visual = $this->visualSelector->selectRasterBytes($asset);
				if (null !== $visual) {
					$imageBytes = $visual['bytes'];
					$imageMime = $visual['mimeType'];
				}
			} elseif ('application/pdf' === $mime) {
				$imageBytes = $ocrResult->coverImageBytes;
				$imageMime = $ocrResult->coverImageMimeType;
			}

			if (null === $imageBytes && (null === $ocrResult->textExcerpt || '' === trim($ocrResult->textExcerpt))) {
				return;
			}

			$targetLocales = $this->localeResolver->resolve($asset, $config, $application);
			$requestVisionOcrForImage = str_starts_with($mime, 'image/') &&
				$config->ocrImagesEnabled &&
				DamEnrichmentConfig::OCR_MODE_VISION_LLM === $config->ocrMode &&
				null !== $imageBytes;

			$output = $provider->enrich(
				new EnrichmentInput(
					title: $asset->getOriginalName() ?? $asset->getTitle(),
					mimeType: $mime,
					targetLocales: $targetLocales,
					maxTags: $config->maxTagsPerAsset,
					imageBytes: $imageBytes,
					imageMimeType: $imageMime,
					textExcerpt: $ocrResult->textExcerpt,
					requestOcr: $requestVisionOcrForImage,
				),
				$config,
			);

			$finalOcrText = $ocrResult->ocrText;
			$finalOcrEngine = $ocrResult->engine;
			if ($requestVisionOcrForImage && null !== $output->ocrText && '' !== trim($output->ocrText)) {
				$finalOcrText = trim($output->ocrText);
				$finalOcrEngine = OcrResult::ENGINE_VISION_LLM;
			}

			$this->proposalManager->stageProposal(
				asset: $asset,
				targetLocales: $targetLocales,
				output: $output,
				ocrText: $finalOcrText,
				ocrEngine: $finalOcrEngine,
				config: $config,
			);
		} catch (\Throwable $exception) {
			$this->logger->warning('AI DAM enrichment failed cleanly: '.$exception->getMessage(), [
				'asset_id' => $asset->getId(),
			]);
		}
	}
}
