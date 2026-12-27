<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Translation\TranslationJobService;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Translation\Service\AiDraftTranslationOrchestrator;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;

final readonly class TranslationPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineActionHandlerInterface,
	PipelineContextLinkProviderInterface
{
	public const GROUP = 'Localization & Translation';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private TranslatableTargetRegistry $targetRegistry,
		private AiDraftTranslationOrchestrator $aiOrchestrator,
		private TranslationJobService $jobService,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: 'translation.drift_detected',
				label: 'Translation Drift Detected',
				pluginSlug: 'iikiti-translation',
				group: self::GROUP,
				description: 'Fires post-commit when a previously current translation locale becomes drifted after a source update.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('object_type', 'Object Type', 'output', 'string'),
					new PipelineSocketDefinition('object_id', 'Object ID', 'output', 'number'),
					new PipelineSocketDefinition('source_locale', 'Source Locale', 'output', 'string'),
					new PipelineSocketDefinition('target_locale', 'Target Locale', 'output', 'string'),
					new PipelineSocketDefinition('source_hash', 'Source Hash', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: 'translation.job_completed',
				label: 'Translation Job Completed',
				pluginSlug: 'iikiti-translation',
				group: self::GROUP,
				description: 'Fires post-commit when an asynchronous translation job finishes.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('job_id', 'Job ID', 'output', 'number'),
					new PipelineSocketDefinition('object_type', 'Object Type', 'output', 'string'),
					new PipelineSocketDefinition('object_id', 'Object ID', 'output', 'number'),
					new PipelineSocketDefinition('target_locale', 'Target Locale', 'output', 'string'),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: 'translation.import_applied',
				label: 'Translation Import Applied',
				pluginSlug: 'iikiti-translation',
				group: self::GROUP,
				description: 'Fires post-commit when an XLIFF 2.1 or JSON translation package is applied to draft storage.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('source_locale', 'Source Locale', 'output', 'string'),
					new PipelineSocketDefinition('target_locale', 'Target Locale', 'output', 'string'),
					new PipelineSocketDefinition('applied_items', 'Applied Items', 'output', 'number'),
					new PipelineSocketDefinition('applied_units', 'Applied Units', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'translation.create_job',
				label: 'Create Translation Job',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: 'iikiti-translation',
				group: self::GROUP,
				description: 'Creates an idempotent TranslationJob for a target object and locale.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('object_type', 'Object Type', 'input', 'string', required: true),
					new PipelineSocketDefinition('object_id', 'Object ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('target_locale', 'Target Locale', 'input', 'string', required: true),
					new PipelineSocketDefinition('provider_key', 'Provider Key', 'input', 'string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('job_id', 'Job ID', 'output', 'number'),
				],
			),
			new PipelineActionDescriptor(
				key: 'translation.ai_draft',
				label: 'Generate AI Translation Draft',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: 'iikiti-translation',
				group: self::GROUP,
				description: 'Generates AI draft translations for missing or drifted units and routes to editorial review.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('object_type', 'Object Type', 'input', 'string', required: true),
					new PipelineSocketDefinition('object_id', 'Object ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('target_locale', 'Target Locale', 'input', 'string', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('ok', 'Succeeded', 'output', 'boolean'),
					new PipelineSocketDefinition('total_applied', 'Units Applied', 'output', 'number'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return in_array($actionKey, ['translation.create_job', 'translation.ai_draft'], true) ? $this : null;
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$site = $this->entityManager->find(Site::class, $context->siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite('iikiti-translation', $site)) {
			return PipelineNodeResult::throwError('plugin_inactive', 'iikiti-translation is not active for this site.');
		}

		$objectType = is_string($context->inputs['object_type'] ?? null) ? trim($context->inputs['object_type']) : '';
		$objectId = is_numeric($context->inputs['object_id'] ?? null) ? (int) $context->inputs['object_id'] : 0;
		$targetLocale = is_string($context->inputs['target_locale'] ?? null) ? trim($context->inputs['target_locale']) : '';

		$provider = $this->targetRegistry->get($objectType);
		$object = null !== $provider && $objectId > 0 ? $provider->loadObject($context->siteId, $objectId) : null;
		if (null === $object || '' === $targetLocale) {
			return PipelineNodeResult::throwError('invalid_input', 'Valid object_type, object_id, and target_locale are required.');
		}

		$actor = new User();

		if ('translation.create_job' === $context->nodeKey) {
			$providerKey = is_string($context->inputs['provider_key'] ?? null) ? trim($context->inputs['provider_key']) : null;
			$created = $this->jobService->createForObject($object, $objectType, [$targetLocale], null, $providerKey, $actor);
			$jobId = is_array($created[0] ?? null) && is_numeric($created[0]['id'] ?? null) ? (int) $created[0]['id'] : 0;

			return PipelineNodeResult::continue(['job_id' => $jobId]);
		}

		if ('translation.ai_draft' === $context->nodeKey) {
			$sourceLocale = $object->getDefaultLocale()?->getTag() ?? ($site->getDefaultLocale()?->getTag() ?? 'en');
			$result = $this->aiOrchestrator->translateObject($site, $objectType, $object, $sourceLocale, $targetLocale, $actor, submitForReview: true, actorType: 'system');
			if (!$result['ok']) {
				return PipelineNodeResult::throwError('ai_draft_failed', $result['error'] ?? 'AI draft translation failed.');
			}

			return PipelineNodeResult::continue(['ok' => true, 'total_applied' => $result['totalApplied']]);
		}

		return PipelineNodeResult::throwError('unsupported_action', sprintf('Unsupported translation pipeline action "%s".', $context->nodeKey));
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['translation', 'page', 'customcontententry'], true);
	}

	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return [
			'label' => 'Translation Management',
			'path' => '/translations',
		];
	}
}
