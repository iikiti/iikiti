<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Immutable description of a category overlap between a candidate plugin and
 * an already-installed or active plugin.
 */
#[Exclude]
final readonly class PluginCategoryOverlap
{
	public const string ROLE_PRIMARY = 'primary';
	public const string ROLE_SECONDARY = 'secondary';

	/**
	 * @param 'primary'|'secondary' $candidateRole
	 * @param 'primary'|'secondary' $existingRole
	 */
	public function __construct(
		public string $pluginSlug,
		public string $pluginName,
		public string $category,
		public string $candidateRole,
		public string $existingRole,
	) {
	}

	/**
	 * @return array{plugin: string, pluginName: string, category: string, candidateRole: string, existingRole: string}
	 */
	public function toArray(): array
	{
		return [
			'plugin' => $this->pluginSlug,
			'pluginName' => $this->pluginName,
			'category' => $this->category,
			'candidateRole' => $this->candidateRole,
			'existingRole' => $this->existingRole,
		];
	}
}
