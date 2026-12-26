<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Settings;

use iikiti\CMS\Settings\Schema\SettingsPostSaveHookInterface;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\Pwa\Cache\PendingPwaCacheInvalidationQueue;

final readonly class PwaSettingsPostSaveHook implements SettingsPostSaveHookInterface
{
	public function __construct(
		private PendingPwaCacheInvalidationQueue $queue,
	) {
	}

	#[\Override]
	public function supports(string $namespace): bool
	{
		return PwaSettingsSchemaProvider::NAMESPACE === $namespace;
	}

	#[\Override]
	public function onAfterSave(SettingsSchema $schema, SettingsScope $scope, int $targetId, array $values): void
	{
		if (SettingsScope::Site === $scope && $targetId > 0) {
			$this->queue->enqueue($targetId);
		}
	}
}
