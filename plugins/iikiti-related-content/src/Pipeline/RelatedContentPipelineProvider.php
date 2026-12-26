<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\RelatedContent\RelatedContentBundle;

final readonly class RelatedContentPipelineProvider implements PipelineTriggerProviderInterface, PipelineActionProviderInterface, PipelineContextLinkProviderInterface
{
	public const string GROUP = 'Related Content & Recommendations';
	public const string TRIGGER_LINKS_CHANGED = 'related_content.links_changed';
	public const string TRIGGER_SUGGESTION_CREATED = 'related_content.suggestion_created';
	public const string TRIGGER_SUGGESTION_DECIDED = 'related_content.suggestion_decided';
	public const string ACTION_ADD_LINK = 'related_content.add_link';

	public function __construct(
		private AddRelatedLinkActionHandler $addRelatedLinkActionHandler,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_LINKS_CHANGED,
				label: 'Related Links Changed',
				pluginSlug: RelatedContentBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires after curated related or goes-with links are updated for an object.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('source_object_id', 'Source Object ID', 'output', 'number'),
					new PipelineSocketDefinition('relation_kind', 'Relation Kind', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_SUGGESTION_CREATED,
				label: 'Related Suggestion Created',
				pluginSlug: RelatedContentBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a new pending recommendation suggestion is created.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('suggestion_id', 'Suggestion ID', 'output', 'number'),
					new PipelineSocketDefinition('source_object_id', 'Source Object ID', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_SUGGESTION_DECIDED,
				label: 'Related Suggestion Decided',
				pluginSlug: RelatedContentBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an editor approves or dismisses a pending recommendation suggestion.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('suggestion_id', 'Suggestion ID', 'output', 'number'),
					new PipelineSocketDefinition('decision', 'Decision', 'output', 'string'),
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
				key: self::ACTION_ADD_LINK,
				label: 'Add Related Content Link',
				kind: PipelineNodeKind::ACTION,
				pluginSlug: RelatedContentBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Appends a curated related, goes-with, or exclude link between two objects in the same site.',
				executionModes: [PipelineExecutionMode::ASYNC],
				inputSockets: [
					new PipelineSocketDefinition('source_object_id', 'Source Object ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('target_object_id', 'Target Object ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('relation_kind', 'Relation Kind', 'input', 'string'),
				],
				outputSockets: [
					new PipelineSocketDefinition('added', 'Added', 'output', 'boolean'),
					new PipelineSocketDefinition('reason', 'Reason', 'output', 'string'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return self::ACTION_ADD_LINK === $actionKey ? $this->addRelatedLinkActionHandler : null;
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return 'related_content' === $contextType;
	}

	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		if ('related_content' !== $contextType) {
			return null;
		}

		return [
			'label' => 'Related Content',
			'path' => '/related-content'.('' !== $contextId ? '?objectId='.rawurlencode($contextId) : ''),
		];
	}
}
