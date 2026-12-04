<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

/**
 * Result of resolving the 3-tier editing mode hierarchy:
 * Target override -> Site override -> Application default -> Collaborative.
 */
final readonly class ResolvedEditingMode
{
	/**
	 * @param 'target'|'site'|'application'|'default' $source
	 */
	public function __construct(
		public EditingMode $effectiveMode,
		public string $source,
		public EditingModeOverride $targetSetting = EditingModeOverride::Inherit,
		public EditingModeOverride $siteSetting = EditingModeOverride::Inherit,
		public EditingMode $applicationSetting = EditingMode::Collaborative,
	) {
	}

	/**
	 * @return array{
	 *     effectiveMode: string,
	 *     source: string,
	 *     targetSetting: string,
	 *     siteSetting: string,
	 *     applicationSetting: string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'effectiveMode' => $this->effectiveMode->value,
			'source' => $this->source,
			'targetSetting' => $this->targetSetting->value,
			'siteSetting' => $this->siteSetting->value,
			'applicationSetting' => $this->applicationSetting->value,
		];
	}
}
