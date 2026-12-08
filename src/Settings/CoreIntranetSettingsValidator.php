<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsValidatorInterface;
use iikiti\CMS\Url\UriHelper;

final readonly class CoreIntranetSettingsValidator implements SettingsValidatorInterface
{
	#[\Override]
	public function supports(string $namespace): bool
	{
		return 'core.site.intranet' === $namespace;
	}

	#[\Override]
	public function validate(SettingsSchema $schema, SettingsScope $scope, int $targetId, array $values, array $current): array
	{
		$loginPath = $values['loginPath'] ?? null;
		if (is_string($loginPath) && '' !== trim($loginPath) && !UriHelper::isSafeInternalPath($loginPath)) {
			return ['Login Path must be a safe internal path starting with "/".'];
		}

		return [];
	}
}
