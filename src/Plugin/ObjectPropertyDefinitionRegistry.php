<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Collects plugin-defined and custom-content-type-defined object properties
 * lazily so container compilation and CLI commands never require live DB access.
 */
final class ObjectPropertyDefinitionRegistry implements ResetInterface
{
	/** @var array<string,ObjectPropertyDefinition>|null */
	private ?array $definitions = null;

	/** @param iterable<ObjectPropertyDefinitionProviderInterface> $providers */
	public function __construct(
		#[AutowireIterator('iikiti.cms.object_property_definition')]
		private readonly iterable $providers,
	) {
	}

	public function get(string $objectType, string $propertyName, ?int $siteId = null): ?ObjectPropertyDefinition
	{
		$definitions = $this->ensureLoaded();
		$type = strtolower($objectType);
		if (null !== $siteId) {
			$siteScoped = $definitions[$siteId.'::'.$type.'::'.$propertyName] ?? null;
			if (null !== $siteScoped) {
				return $siteScoped;
			}
			$globalScoped = $definitions['0::'.$type.'::'.$propertyName] ?? null;
			if (null !== $globalScoped) {
				return $globalScoped;
			}
		}
		$definition = $definitions[$type.'::'.$propertyName] ?? null;
		if (null !== $definition) {
			return $definition;
		}
		if (null === $siteId) {
			$globalScoped = $definitions['0::'.$type.'::'.$propertyName] ?? null;
			if (null !== $globalScoped) {
				return $globalScoped;
			}
		}

		$shortNameMatches = [];
		foreach ($definitions as $candidate) {
			$parts = explode('\\', $candidate->objectType);
			if (strtolower((string) end($parts)) === $type && $candidate->propertyName === $propertyName) {
				if (null !== $siteId && null !== $candidate->siteId && $candidate->siteId !== $siteId && 0 !== $candidate->siteId) {
					continue;
				}
				$shortNameMatches[] = $candidate;
			}
		}
		if (1 === count($shortNameMatches)) {
			return $shortNameMatches[0];
		}
		if (count($shortNameMatches) > 1) {
			throw new \LogicException(sprintf('Object property type "%s" is ambiguous; declare its discriminator value.', $objectType));
		}

		return $definitions['*::'.$propertyName] ?? null;
	}

	/** @return list<ObjectPropertyDefinition> */
	public function all(): array
	{
		return array_values($this->ensureLoaded());
	}

	#[\Override]
	public function reset(): void
	{
		$this->definitions = null;
	}

	/** @return array<string, ObjectPropertyDefinition> */
	private function ensureLoaded(): array
	{
		if (null !== $this->definitions) {
			return $this->definitions;
		}

		$loaded = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getObjectPropertyDefinitions() as $definition) {
				if (!$definition instanceof ObjectPropertyDefinition) {
					throw new \LogicException(sprintf('%s returned a value that is not an ObjectPropertyDefinition.', $provider::class));
				}

				$key = $definition->key();
				if (isset($loaded[$key])) {
					throw new \LogicException(sprintf('Object property definition "%s" is registered more than once.', $key));
				}
				$loaded[$key] = $definition;
			}
		}

		return $this->definitions = $loaded;
	}
}
