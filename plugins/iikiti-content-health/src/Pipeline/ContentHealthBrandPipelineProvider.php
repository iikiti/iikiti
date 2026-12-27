<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

final readonly class ContentHealthBrandPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineActionHandlerInterface
{
	public const string GROUP = 'Content Health & Compliance';
	public const string TRIGGER_BRAND_LINT_BLOCKED = 'content_health.brand_lint_blocked';
	public const string ACTION_RUN_BRAND_LINT = 'content_health.run_brand_lint';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private BrandComplianceLinterService $linter,
		private PluginActivationChecker $activationChecker,
	) {
	}

	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_BRAND_LINT_BLOCKED,
				label: 'Brand & Regulatory Compliance Blocked',
				pluginSlug: ContentHealthSettings::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a strict brand voice, glossary, regulatory claim, or PII check blocks an approval or publish transition. Emits sanitized counts and codes only (never raw PII).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('object_type', 'Object Type', 'output', 'string'),
					new PipelineSocketDefinition('object_id', 'Object ID', 'output', 'number'),
					new PipelineSocketDefinition('transition', 'Transition', 'output', 'string'),
					new PipelineSocketDefinition('error_count', 'Error Count', 'output', 'number'),
					new PipelineSocketDefinition('warning_count', 'Warning Count', 'output', 'number'),
					new PipelineSocketDefinition('categories', 'Categories', 'output', 'array'),
					new PipelineSocketDefinition('codes', 'Violation Codes', 'output', 'array'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	/**
	 * @return list<PipelineActionDescriptor>
	 */
	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_RUN_BRAND_LINT,
				label: 'Run Brand & Regulatory Linter',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: ContentHealthSettings::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Runs the deterministic Brand Voice, Glossary, Regulatory Claim & PII linter on a content object and outputs sanitized counts and pass/fail status.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('object_id', 'Object ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('content_locale', 'Content Locale', 'input', 'string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('passed', 'Passed', 'output', 'boolean'),
					new PipelineSocketDefinition('error_count', 'Error Count', 'output', 'number'),
					new PipelineSocketDefinition('warning_count', 'Warning Count', 'output', 'number'),
					new PipelineSocketDefinition('has_pii_errors', 'Has PII Errors', 'output', 'boolean'),
					new PipelineSocketDefinition('content_hash', 'Content Hash', 'output', 'string'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return self::ACTION_RUN_BRAND_LINT === $actionKey ? $this : null;
	}

	#[\Override]
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$objectId = is_numeric($context->inputs['object_id'] ?? null) ? (int) $context->inputs['object_id'] : 0;
		if ($objectId <= 0 || $context->siteId <= 0) {
			return PipelineNodeResult::throwError('invalid_input', 'Valid siteId and object_id are required.');
		}

		$site = $this->entityManager->find(Site::class, $context->siteId);
		if (!$site instanceof Site) {
			return PipelineNodeResult::throwError('site_not_found', 'Site not found.');
		}
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return PipelineNodeResult::throwError('plugin_inactive', 'Content Health plugin is not active for this site.');
		}

		$object = $this->entityManager->find(DbObject::class, $objectId);
		if (!$object instanceof DbObject || (int) $object->getSiteId() !== $context->siteId) {
			return PipelineNodeResult::throwError('object_not_found', 'Target object not found in this site.');
		}

		$locale = is_string($context->inputs['content_locale'] ?? null) && '' !== trim($context->inputs['content_locale']) ?
			trim($context->inputs['content_locale']) :
			null;

		SiteRegistry::pushSite($site);
		try {
			$report = $this->linter->lintObject($object, $site, $locale, draft: true);
		} finally {
			SiteRegistry::popSite();
		}

		return PipelineNodeResult::continue([
			'passed' => 0 === $report->errorCount,
			'error_count' => $report->errorCount,
			'warning_count' => $report->warningCount,
			'has_pii_errors' => $report->hasPiiErrors,
			'content_hash' => $report->contentHash,
		]);
	}
}
