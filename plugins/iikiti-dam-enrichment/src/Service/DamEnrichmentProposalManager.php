<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetPublishGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\DigitalAssetTag;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetTagRepository;
use iikiti\CMS\Repository\Workflow\WorkflowDefinitionRepository;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Value\LocalizedValue;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManagerInterface;
use iikiti\Extension\DamEnrichment\Entity\DamEnrichmentProposal;
use iikiti\Extension\DamEnrichment\Guard\EnrichmentPublishGuard;
use iikiti\Extension\DamEnrichment\Provider\EnrichmentOutput;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Workflow\DamEnrichmentWorkflowProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Manages the lifecycle of {@see DamEnrichmentProposal} records: staging AI
 * proposals, starting durable Workflow Task Inbox review instances, superseding
 * prior pending proposals, editing, applying approved metadata non-destructively
 * to {@see AbstractDigitalAsset}, and rejecting proposals.
 */
final class DamEnrichmentProposalManager
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DamEnrichmentProposalRepository $proposals,
		private readonly DigitalAssetRepository $assets,
		private readonly DigitalAssetTagRepository $tags,
		private readonly WorkflowDefinitionRepository $workflowDefinitions,
		#[Autowire(lazy: true)]
		private readonly WorkflowInstanceManagerInterface $workflowInstances,
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly EnrichmentResultSanitizer $sanitizer,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly ?RenderedFragmentCache $fragmentCache = null,
		private readonly ?AuditRecorder $auditRecorder = null,
		/** @var iterable<DigitalAssetPublishGuardInterface> */
		#[AutowireIterator('iikiti.digital_asset_publish_guard')]
		private readonly iterable $publishGuards = [],
	) {
	}

	/**
	 * Stages a new enrichment proposal, supersedes any open pending proposals
	 * for the asset, and starts a durable `dam-enrichment-review` workflow instance.
	 *
	 * @param list<string> $targetLocales
	 */
	public function stageProposal(
		AbstractDigitalAsset $asset,
		array $targetLocales,
		EnrichmentOutput $output,
		?string $ocrText,
		string $ocrEngine,
		DamEnrichmentConfig $config,
	): DamEnrichmentProposal {
		$assetId = $asset->getId();
		if (null === $assetId) {
			throw new \LogicException('Asset must be persisted before staging an enrichment proposal.');
		}

		$this->supersedePendingForAsset($assetId, 'Superseded by a new AI DAM enrichment run.');

		$proposal = new DamEnrichmentProposal(
			assetId: $assetId,
			targetLocales: $targetLocales,
			assetVersion: $asset->getCurrentVersion(),
			assetChecksum: $asset->getChecksum(),
			proposedAlt: $output->alt,
			proposedDescription: $output->description,
			proposedTags: $output->tags,
			proposedOcrText: $ocrText,
			ocrEngine: $ocrEngine,
			provider: $config->provider,
			model: $config->model,
			decorativeSuggested: $output->decorative,
		);

		$this->entityManager->persist($proposal);
		$this->entityManager->flush();

		$version = $this->resolveReviewWorkflowVersion();
		$site = $this->primarySite($asset);
		$idempotencyKey = sprintf('dam_enrichment_proposal:%s', (string) $proposal->getId());

		try {
			$instance = $this->workflowInstances->start(
				version: $version,
				site: $site,
				subjectType: 'digital_asset',
				subjectId: $assetId,
				context: [
					'proposalId' => (string) $proposal->getId(),
					'provider' => $config->provider,
					'model' => $config->model,
					'ocrEngine' => $ocrEngine,
					'targetLocales' => $targetLocales,
				],
				actor: null,
				idempotencyKey: $idempotencyKey,
			);
		} catch (\Throwable $exception) {
			$proposal->markSuperseded();
			$this->entityManager->flush();

			throw $exception;
		}

		$proposal->setWorkflowInstanceId($instance->getId());
		$this->entityManager->flush();

		return $proposal;
	}

	public function supersedePendingForAsset(int|string $assetId, string $reason): int
	{
		$pending = $this->proposals->findPendingByAsset($assetId);
		if ([] === $pending) {
			return 0;
		}

		$instanceIds = [];
		$count = 0;
		foreach ($pending as $proposal) {
			$proposal->markSuperseded();
			$instanceId = $proposal->getWorkflowInstanceId();
			if (null !== $instanceId) {
				$instanceIds[] = $instanceId;
			}
			++$count;
		}
		$this->entityManager->flush();

		foreach ($instanceIds as $instanceId) {
			try {
				$instance = $this->workflowInstances->find($instanceId);
				if ($instance instanceof WorkflowInstance && 'terminated' !== $instance->getExecutionState()) {
					$this->workflowInstances->terminateInstance($instance, null, $reason);
				}
			} catch (\Throwable) {
				// Proposal is already superseded and flushed; avoid detaching caller entities on lock conflict.
			}
		}

		return $count;
	}

	/**
	 * Updates editable fields on a pending proposal before approval.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function updatePendingProposal(DamEnrichmentProposal $proposal, array $payload): DamEnrichmentProposal
	{
		if (!$proposal->isPending()) {
			throw new \LogicException('Only pending enrichment proposals can be edited.');
		}

		$config = $this->configResolver->resolve();
		$sanitized = $this->sanitizer->sanitize(
			[
				'alt' => $payload['proposedAlt'] ?? $proposal->getProposedAlt() ?? [],
				'description' => $payload['proposedDescription'] ?? $proposal->getProposedDescription() ?? [],
				'tags' => $payload['proposedTags'] ?? $proposal->getProposedTags() ?? [],
				'decorative' => $payload['decorativeSuggested'] ?? $proposal->isDecorativeSuggested(),
				'ocr_text' => array_key_exists('proposedOcrText', $payload) ? $payload['proposedOcrText'] : $proposal->getProposedOcrText(),
			],
			$proposal->getTargetLocales(),
			$config->maxTagsPerAsset,
			$config->maxOcrBytes,
		);

		if (array_key_exists('proposedAlt', $payload)) {
			$proposal->setProposedAlt($sanitized['alt']);
		}
		if (array_key_exists('proposedDescription', $payload)) {
			$proposal->setProposedDescription($sanitized['description']);
		}
		if (array_key_exists('proposedTags', $payload)) {
			$proposal->setProposedTags($sanitized['tags']);
		}
		if (array_key_exists('proposedOcrText', $payload)) {
			$proposal->setProposedOcrText($sanitized['ocrText']);
		}
		if (array_key_exists('decorativeSuggested', $payload)) {
			$proposal->setDecorativeSuggested($sanitized['decorative']);
		}
		if (array_key_exists('reviewNotes', $payload)) {
			$notes = is_string($payload['reviewNotes']) ? $this->sanitizer->sanitizePlainText($payload['reviewNotes'], 2000) : '';
			$proposal->setReviewNotes('' === $notes ? null : $notes);
		}

		$this->entityManager->flush();

		return $proposal;
	}

	/**
	 * Applies an approved proposal to its target asset inside the active
	 * workflow transaction. Marks proposal `approved` BEFORE flipping visibility
	 * so `EnrichmentPublishGuard` never self-blocks.
	 */
	public function applyProposalFromWorkflow(
		WorkflowInstance $instance,
		?User $actor,
		bool $publish,
		?string $reviewNotes = null,
	): void {
		$instanceId = $instance->getId();
		if (null === $instanceId) {
			throw new \LogicException('Workflow instance must be persisted.');
		}

		$proposal = $this->proposals->findByWorkflowInstanceId($instanceId);
		if (!$proposal instanceof DamEnrichmentProposal) {
			throw new \LogicException('No enrichment proposal is linked to this workflow instance.');
		}
		if (!$proposal->isPending()) {
			throw new \LogicException(sprintf('Enrichment proposal is "%s" and cannot be approved.', $proposal->getStatus()));
		}

		$asset = $this->assets->find($proposal->getAssetId());
		if (!$asset instanceof AbstractDigitalAsset) {
			throw new \LogicException('Target digital asset no longer exists.');
		}

		if (
			null !== $proposal->getAssetChecksum() &&
			null !== $asset->getChecksum() &&
			$proposal->getAssetChecksum() !== $asset->getChecksum()
		) {
			throw new \LogicException('Target asset binary changed after this enrichment proposal was generated; please re-run enrichment.');
		}

		$config = $this->configResolver->resolve();

		// 1. Merge localized alt text non-destructively.
		$proposedAlt = $proposal->getProposedAlt() ?? [];
		if ([] !== $proposedAlt) {
			$asset->setDefaultAlt($this->mergeLocalizedValue($asset->getDefaultAlt(), $proposedAlt));
		}

		// 2. Merge localized descriptions non-destructively.
		$proposedDescription = $proposal->getProposedDescription() ?? [];
		if ([] !== $proposedDescription) {
			$asset->setDescription($this->mergeLocalizedValue($asset->getDescription(), $proposedDescription));
		}

		// 3. Attach normalized tags in configured namespace.
		foreach ($proposal->getProposedTags() ?? [] as $tagName) {
			$tag = $this->findOrCreateTag($tagName, $config->tagNamespace);
			if (null !== $tag) {
				$asset->addTag($tag);
			}
		}

		// 4. Apply approved OCR text if present.
		$ocrText = $proposal->getProposedOcrText();
		if (null !== $ocrText && '' !== trim($ocrText)) {
			$asset->setExtractedText(trim($ocrText));
		}

		$sanitizedNotes = null !== $reviewNotes ? $this->sanitizer->sanitizePlainText($reviewNotes, 2000) : null;
		if ('' === $sanitizedNotes) {
			$sanitizedNotes = null;
		}

		// 5. Mark approved first, then invoke registered publish guards and optionally flip visibility.
		$proposal->markApproved($actor?->getId(), $sanitizedNotes);
		if ($publish) {
			if (AbstractDigitalAsset::VISIBILITY_PUBLIC !== $asset->getVisibility()) {
				foreach ($this->publishGuards as $publishGuard) {
					if ($publishGuard instanceof EnrichmentPublishGuard) {
						continue;
					}
					$publishGuard->assertCanPublish($asset, $actor);
				}
			}
			$asset->setVisibility(AbstractDigitalAsset::VISIBILITY_PUBLIC);
		}

		// WorkflowInstanceManager::applyTransition() owns the single flush/commit for this transaction.
		$this->fragmentCache?->invalidateCmsDependencies();
		$this->eventDispatcher->dispatch(new DigitalAssetEvent($asset), DigitalAssetEvents::UPDATED);

		$this->auditRecorder?->record(
			sprintf('Approved AI enrichment proposal #%s for asset "%s"%s', (string) $proposal->getId(), $asset->getTitle(), $publish ? ' and published' : ''),
			$publish ? 'dam_proposal_published' : 'dam_proposal_approved',
			'dam_enrichment_proposal',
			$proposal->getId(),
			null,
			[
				'assetId' => $asset->getId(),
				'workflowInstanceId' => $instanceId,
				'locales' => array_keys($proposedAlt),
				'tagCount' => count($proposal->getProposedTags() ?? []),
				'published' => $publish,
			],
		);
	}

	public function rejectProposalFromWorkflow(
		WorkflowInstance $instance,
		?User $actor,
		?string $reviewNotes = null,
	): void {
		$instanceId = $instance->getId();
		if (null === $instanceId) {
			return;
		}
		$proposal = $this->proposals->findByWorkflowInstanceId($instanceId);
		if (!$proposal instanceof DamEnrichmentProposal || !$proposal->isPending()) {
			return;
		}

		$sanitizedNotes = null !== $reviewNotes ? $this->sanitizer->sanitizePlainText($reviewNotes, 2000) : null;
		$proposal->markRejected($actor?->getId(), '' === $sanitizedNotes ? null : $sanitizedNotes);

		$this->auditRecorder?->record(
			sprintf('Rejected AI enrichment proposal #%s for asset #%s', (string) $proposal->getId(), (string) $proposal->getAssetId()),
			'dam_proposal_rejected',
			'dam_enrichment_proposal',
			$proposal->getId(),
			null,
			[
				'assetId' => $proposal->getAssetId(),
				'workflowInstanceId' => $instanceId,
			],
		);
	}

	private function resolveReviewWorkflowVersion(): WorkflowDefinitionVersion
	{
		$definition = $this->workflowDefinitions->findOneBy([
			'ownerType' => 'plugin',
			'ownerKey' => DamEnrichmentConfig::PLUGIN_SLUG,
			'key' => DamEnrichmentWorkflowProvider::WORKFLOW_KEY,
		]);
		if (!$definition instanceof WorkflowDefinition) {
			throw new \LogicException('The "dam-enrichment-review" workflow definition is not synchronized. Run php bin/console iikiti:workflow:sync-definitions.');
		}

		$version = $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy([
			'definition' => $definition,
			'version' => $definition->getCurrentVersion(),
		]);
		if (!$version instanceof WorkflowDefinitionVersion) {
			throw new \LogicException('The "dam-enrichment-review" workflow definition version is missing.');
		}

		return $version;
	}

	private function primarySite(AbstractDigitalAsset $asset): ?Site
	{
		$sites = $asset->getAccessSites();
		if (1 !== $sites->count()) {
			// Multi-site or site-less assets route to global admins rather than a single-site manager.
			return null;
		}

		$first = $sites->first();

		return $first instanceof Site ? $first : null;
	}

	/**
	 * @param array<string,string> $newTranslations
	 */
	private function mergeLocalizedValue(LocalizedValue|string|null $existing, array $newTranslations): LocalizedValue
	{
		$merged = [];
		if ($existing instanceof LocalizedValue) {
			foreach ($existing->getTranslations() as $locale => $text) {
				$merged[$locale] = $text;
			}
		} elseif (is_string($existing) && '' !== trim($existing)) {
			$merged['und'] = trim($existing);
		}

		foreach ($newTranslations as $locale => $text) {
			$tag = LocaleTag::tryFromString($locale);
			if (null === $tag || '' === trim($text)) {
				continue;
			}
			$merged[(string) $tag] = trim($text);
		}

		return LocalizedValue::fromTranslations($merged);
	}

	private function findOrCreateTag(string $name, string $namespace): ?DigitalAssetTag
	{
		$trimmed = trim($name);
		if ('' === $trimmed) {
			return null;
		}
		try {
			$slug = DigitalAssetTag::slugify($trimmed);
			$normalizedNamespace = DigitalAssetTag::normalizeNamespace($namespace);
		} catch (\InvalidArgumentException) {
			return null;
		}

		$existing = $this->tags->findOneBy([
			'namespace' => $normalizedNamespace,
			'slug' => $slug,
		]);
		if ($existing instanceof DigitalAssetTag) {
			return $existing;
		}

		$tag = new DigitalAssetTag($trimmed, $normalizedNamespace, $slug);
		$this->entityManager->persist($tag);

		return $tag;
	}
}
