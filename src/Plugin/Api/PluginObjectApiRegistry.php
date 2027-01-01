<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Api;

use iikiti\CMS\Entity\DbObject;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Registry of plugin `DbObject` subtypes exposed via the generic Plugin Object API.
 */
final class PluginObjectApiRegistry
{
	/** @var array<string, array<string, class-string<DbObject>>>|null */
	private ?array $map = null;

	/** @param iterable<PluginObjectApiProviderInterface> $providers */
	public function __construct(
		#[AutowireIterator('iikiti.plugin.object_api_provider')]
		private readonly iterable $providers = [],
	) {
	}

	/**
	 * @return array<string, class-string<DbObject>>
	 */
	public function getTypesForPlugin(string $slug): array
	{
		$this->init();

		return $this->map[$slug] ?? [];
	}

	/**
	 * @return class-string<DbObject>|null
	 */
	public function resolveType(string $slug, string $type): ?string
	{
		$types = $this->getTypesForPlugin($slug);

		return $types[$type] ?? null;
	}

	private function init(): void
	{
		if (null !== $this->map) {
			return;
		}
		$this->map = [];
		foreach ($this->providers as $provider) {
			$slug = $provider->getPluginSlug();
			$this->map[$slug] = array_merge($this->map[$slug] ?? [], $provider->getExposedObjectTypes());
		}
	}
}
