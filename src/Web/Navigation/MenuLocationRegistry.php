<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Navigation;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates all registered {@see MenuLocation} slots from core and plugins.
 */
final class MenuLocationRegistry
{
	public const string SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

	/** @var array<string, MenuLocation>|null */
	private ?array $locations = null;

	/** @param iterable<MenuLocationProviderInterface> $providers */
	public function __construct(
		#[AutowireIterator('iikiti.cms.menu_location_provider')]
		private readonly iterable $providers = [],
	) {
	}

	/** @return list<MenuLocation> */
	public function all(): array
	{
		return array_values($this->load());
	}

	public function get(string $slug): ?MenuLocation
	{
		return $this->load()[$slug] ?? null;
	}

	public function has(string $slug): bool
	{
		return isset($this->load()[$slug]);
	}

	public static function validateSlug(string $slug): string
	{
		$normalized = strtolower(trim($slug));
		if ('' === $normalized || strlen($normalized) > 64 || 1 !== preg_match(self::SLUG_PATTERN, $normalized)) {
			throw new \InvalidArgumentException('Menu location must be lowercase alphanumeric/hyphens (1-64 chars).');
		}

		return $normalized;
	}

	/** @return array<string, MenuLocation> */
	private function load(): array
	{
		if (null !== $this->locations) {
			return $this->locations;
		}

		$map = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getMenuLocations() as $location) {
				$slug = self::validateSlug($location->slug);
				$map[$slug] = new MenuLocation($slug, $location->label, $location->description);
			}
		}

		$this->locations = $map;

		return $map;
	}
}
