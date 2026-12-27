<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final readonly class ExternalPluginUpdateCheckTaskProvider implements ScheduledTaskProviderInterface
{
	public function getKey(): string
	{
		return 'external_plugin_update_check';
	}

	public function getName(): string
	{
		return 'Check external plugins for updates';
	}

	public function getScope(): string
	{
		return 'global';
	}

	public function allowsOverlap(): bool
	{
		return false;
	}

	public function getOptionsSchema(): array
	{
		return [];
	}

	public function validateOptions(array $options): array
	{
		if ([] !== $options) {
			throw new \InvalidArgumentException('External plugin update check accepts no options.');
		}

		return [];
	}

	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		if (null !== $siteId) {
			throw new \InvalidArgumentException('External plugin update check schedules must be global.');
		}

		return [];
	}

	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		if (null !== $siteId) {
			throw new \InvalidArgumentException('External plugin update check schedules must be global.');
		}

		$timestamp = gmdate('YmdHi');
		yield new BatchMessage(
			key: 'external_plugins.check',
			type: ExternalPluginUpdateCheckHandler::TYPE,
			payload: [],
			summary: 'Check tracked external plugins for available updates',
			idempotencyKey: 'external-plugin-check:'.$timestamp,
		);
	}
}
