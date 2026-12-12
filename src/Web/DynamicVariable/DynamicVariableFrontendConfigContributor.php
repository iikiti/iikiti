<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;

/**
 * Exposes the active site's dynamic variable catalog into
 * `window.iikiti.config.dynamicVariables` for the block editor variable picker.
 */
final readonly class DynamicVariableFrontendConfigContributor implements FrontendConfigContributorInterface
{
	public function __construct(
		private DynamicVariableRegistry $registry,
	) {
	}

	public function contributeConfig(int $contextId, string $contextType, User $user, array $settingsContext): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$definitions = $this->registry->allDefinitions($site);

		return [
			'dynamicVariables' => array_map(
				static fn (DynamicVariableDefinition $def): array => $def->toArray(),
				$definitions,
			),
		];
	}
}
