<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Guard;

use iikiti\CMS\DigitalAsset\Publish\DigitalAssetPublishGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;

/**
 * Optional publish gate blocking `visibility = public` transitions while an
 * asset has an active pending AI enrichment review proposal in the Workflow
 * Task Inbox (`requireReviewBeforePublish = true`).
 */
final class EnrichmentPublishGuard implements DigitalAssetPublishGuardInterface
{
	public function __construct(
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly DamEnrichmentProposalRepository $proposals,
	) {
	}

	public function assertCanPublish(AbstractDigitalAsset $asset, ?User $actor = null): void
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(DamEnrichmentConfig::PLUGIN_SLUG, $application)) {
			return;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->enabled || !$config->requireReviewBeforePublish) {
			return;
		}

		$assetId = $asset->getId();
		if (null === $assetId) {
			return;
		}

		$pending = $this->proposals->findActivePendingByAsset($assetId);
		if ($pending instanceof DamEnrichmentProposal) {
			throw new DigitalAssetPublishBlockedException(
				assetId: $assetId,
				reason: 'This asset has a pending AI enrichment review task in the Workflow Task Inbox. Approve or reject the enrichment before publishing.',
				details: [
					'proposalId' => $pending->getId(),
					'workflowInstanceId' => $pending->getWorkflowInstanceId(),
				],
			);
		}

		if ($asset instanceof UploadedDigitalAsset && in_array($asset->getProcessingStatus(), ['pending', 'processing'], true)) {
			throw new DigitalAssetPublishBlockedException(
				assetId: $assetId,
				reason: 'This asset is still awaiting AI enrichment processing before it can be published.',
				details: [
					'processingStatus' => $asset->getProcessingStatus(),
				],
			);
		}
	}
}
