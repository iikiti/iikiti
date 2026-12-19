<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;

final class EventsPipelineContextLinkProvider implements PipelineContextLinkProviderInterface
{
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['events_hub', 'event_detail', 'events_resource'], true);
	}

	/** @return array{label: string, path: string}|null */
	public function resolveLink(int $siteId, string $contextType, string $contextId): ?array
	{
		$group = rawurlencode(EventsPipelineTriggerProvider::GROUP);

		return match ($contextType) {
			'events_hub' => [
				'label' => 'Manage Events & Bookings Pipelines',
				'path' => '#/pipelines?group='.$group,
			],
			'event_detail' => [
				'label' => 'Automate This Event',
				'path' => '#/pipelines?group='.$group.'&eventId='.rawurlencode($contextId),
			],
			'events_resource' => [
				'label' => 'Automate This Resource',
				'path' => '#/pipelines?group='.$group.'&resourceId='.rawurlencode($contextId),
			],
			default => null,
		};
	}
}
