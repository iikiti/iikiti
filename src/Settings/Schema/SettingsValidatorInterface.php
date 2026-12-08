<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.cms.settings_validator')]
interface SettingsValidatorInterface
{
	public function supports(string $namespace): bool;

	/**
	 * @param array<string,mixed> $values
	 * @param array<string,mixed> $current
	 *
	 * @return list<string> validation error messages (empty if valid)
	 */
	public function validate(SettingsSchema $schema, SettingsScope $scope, int $targetId, array $values, array $current): array;
}
