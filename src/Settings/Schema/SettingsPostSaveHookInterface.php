<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.cms.settings_post_save_hook')]
interface SettingsPostSaveHookInterface
{
	public function supports(string $namespace): bool;

	/**
	 * @param array<string,mixed> $values
	 */
	public function onAfterSave(SettingsSchema $schema, SettingsScope $scope, int $targetId, array $values): void;
}
