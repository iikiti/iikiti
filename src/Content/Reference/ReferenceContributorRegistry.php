<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Registry aggregating core and active plugin reference contributors,
 * descriptor resolvers, and federated usage providers.
 */
final class ReferenceContributorRegistry implements ResetInterface
{
	/** @var ?list<ReferenceContributorInterface> */
	private ?array $contributors = null;

	/** @var ?list<EntityDescriptorResolverInterface> */
	private ?array $resolvers = null;

	/** @var ?list<FederatedUsageProviderInterface> */
	private ?array $federatedProviders = null;

	/** @var ?array<class-string, list<ReferenceContributorInterface>> */
	private ?array $entityClassMap = null;

	/** @var array<string, ?EntityRef> */
	private array $keyMemo = [];

	/** @var array<string, ?EntityRef> */
	private array $pathMemo = [];

	public function reset(): void
	{
		$this->keyMemo = [];
		$this->pathMemo = [];
	}

	/**
	 * @param iterable<ReferenceContributorInterface>     $contributorsIterable
	 * @param iterable<EntityDescriptorResolverInterface> $resolversIterable
	 * @param iterable<FederatedUsageProviderInterface>   $federatedProvidersIterable
	 */
	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
		#[AutowireIterator('iikiti.content.reference_contributor')]
		private readonly iterable $contributorsIterable = [],
		#[AutowireIterator('iikiti.content.entity_descriptor_resolver')]
		private readonly iterable $resolversIterable = [],
		#[AutowireIterator('iikiti.content.federated_usage_provider')]
		private readonly iterable $federatedProvidersIterable = [],
	) {
	}

	/** @return list<ReferenceContributorInterface> */
	private function contributors(): array
	{
		return $this->contributors ??= $this->materialize($this->contributorsIterable);
	}

	/** @return list<EntityDescriptorResolverInterface> */
	private function resolvers(): array
	{
		return $this->resolvers ??= $this->materialize($this->resolversIterable);
	}

	/** @return list<FederatedUsageProviderInterface> */
	private function federatedProviders(): array
	{
		return $this->federatedProviders ??= $this->materialize($this->federatedProvidersIterable);
	}

	/**
	 * @return list<ReferenceContributorInterface>
	 */
	public function getActiveContributors(?string $sourceType = null): array
	{
		$normalized = null !== $sourceType ? EntityReferenceTypeAliases::normalize($sourceType) : null;
		$result = [];
		foreach ($this->contributors() as $contributor) {
			if (!$this->isPluginActive($contributor->getPluginSlug())) {
				continue;
			}
			if (null !== $normalized) {
				$supported = array_map(EntityReferenceTypeAliases::normalize(...), $contributor->getSupportedSourceTypes());
				if (!in_array($normalized, $supported, true)) {
					continue;
				}
			}
			$result[] = $contributor;
		}

		return $result;
	}

	/**
	 * @return list<EntityDescriptorResolverInterface>
	 */
	public function getActiveResolvers(?string $type = null): array
	{
		$normalized = null !== $type ? EntityReferenceTypeAliases::normalize($type) : null;
		$result = [];
		foreach ($this->resolvers() as $resolver) {
			if (!$this->isPluginActive($resolver->getPluginSlug())) {
				continue;
			}
			if (null !== $normalized) {
				$supported = array_map(EntityReferenceTypeAliases::normalize(...), $resolver->getSupportedTypes());
				if (!in_array($normalized, $supported, true)) {
					continue;
				}
			}
			$result[] = $resolver;
		}

		return $result;
	}

	/**
	 * @return list<FederatedUsageProviderInterface>
	 */
	public function getFederatedProviders(string $targetType): array
	{
		$normalized = EntityReferenceTypeAliases::normalize($targetType);
		$result = [];
		foreach ($this->federatedProviders() as $provider) {
			$supported = array_map(EntityReferenceTypeAliases::normalize(...), $provider->getSupportedTargetTypes());
			if (in_array($normalized, $supported, true)) {
				$result[] = $provider;
			}
		}

		return $result;
	}

	/**
	 * @return list<string>
	 */
	public function getAllRegisteredTypes(): array
	{
		$types = ['internal_path'];
		foreach ($this->getActiveContributors() as $contributor) {
			foreach ($contributor->getSupportedSourceTypes() as $t) {
				$types[] = EntityReferenceTypeAliases::normalize($t);
			}
		}
		foreach ($this->getActiveResolvers() as $resolver) {
			foreach ($resolver->getSupportedTypes() as $t) {
				$types[] = EntityReferenceTypeAliases::normalize($t);
			}
		}
		foreach ($this->federatedProviders() as $provider) {
			foreach ($provider->getSupportedTargetTypes() as $t) {
				$types[] = EntityReferenceTypeAliases::normalize($t);
			}
		}

		$unique = array_values(array_unique(array_filter($types, static fn (string $t): bool => '' !== $t)));
		sort($unique);

		return $unique;
	}

	/**
	 * Resolves a Doctrine entity (including proxy subclasses) to its owning
	 * source tuple via active contributors without hardcoding plugin classes in core.
	 *
	 * @return ?array{sourceType: string, sourceId: string, siteId: int}
	 */
	public function resolveEntitySource(object $entity): ?array
	{
		$map = $this->getEntityClassMap();
		foreach ($map as $class => $contributors) {
			if (!$entity instanceof $class) {
				continue;
			}
			foreach ($contributors as $contributor) {
				if (!$this->isPluginActive($contributor->getPluginSlug())) {
					continue;
				}
				$resolved = $contributor->resolveEntitySource($entity);
				if (null !== $resolved) {
					return [
						'sourceType' => EntityReferenceTypeAliases::normalize($resolved['sourceType']),
						'sourceId' => $resolved['sourceId'],
						'siteId' => $resolved['siteId'],
					];
				}
			}
		}

		return null;
	}

	/**
	 * Batch-resolves entity descriptors across all active resolvers matching `$type`.
	 *
	 * @param list<string> $ids
	 *
	 * @return array<int|string, EntityRef>
	 */
	public function resolveBatch(string $type, array $ids, ?int $siteId = null): array
	{
		$normalized = EntityReferenceTypeAliases::normalize($type);
		$uniqueIds = array_values(array_unique(array_filter($ids, static fn (string $id): bool => '' !== $id)));
		if ([] === $uniqueIds) {
			return [];
		}

		$resolved = [];
		foreach ($this->getActiveResolvers($normalized) as $resolver) {
			$partial = $resolver->resolveBatch($normalized, $uniqueIds, $siteId);
			foreach ($partial as $id => $ref) {
				$resolved[$id] = $ref;
			}
		}

		return $resolved;
	}

	/**
	 * Resolves a secondary key (slug or internal URL path) across matching active resolvers.
	 */
	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		$normalized = EntityReferenceTypeAliases::normalize($type);
		$trimmed = trim($key);
		if ('' === $trimmed) {
			return null;
		}
		$memoKey = "{$siteId}:{$normalized}:{$trimmed}";
		if (array_key_exists($memoKey, $this->keyMemo)) {
			return $this->keyMemo[$memoKey];
		}

		foreach ($this->getActiveResolvers($normalized) as $resolver) {
			$ref = $resolver->resolveByKey($normalized, $trimmed, $siteId);
			if (null !== $ref) {
				return $this->keyMemo[$memoKey] = $ref;
			}
		}

		return $this->keyMemo[$memoKey] = null;
	}

	/**
	 * Resolves an internal path across page, custom content, and product resolvers.
	 */
	public function resolveInternalPath(string $path, int $siteId): ?EntityRef
	{
		$clean = UriHelper::extractPath(trim($path));
		if (null === $clean || '' === $clean) {
			return null;
		}
		$normalizedPath = ltrim($clean, '/');
		if ('' === $normalizedPath) {
			return null;
		}
		$memoKey = "{$siteId}:{$normalizedPath}";
		if (array_key_exists($memoKey, $this->pathMemo)) {
			return $this->pathMemo[$memoKey];
		}

		foreach (['page', 'custom_content_entry', 'product'] as $type) {
			$ref = $this->resolveByKey($type, $normalizedPath, $siteId);
			if (null !== $ref) {
				return $this->pathMemo[$memoKey] = $ref;
			}
		}

		return $this->pathMemo[$memoKey] = null;
	}

	/**
	 * @return array<class-string, list<ReferenceContributorInterface>>
	 */
	private function getEntityClassMap(): array
	{
		if (null !== $this->entityClassMap) {
			return $this->entityClassMap;
		}

		$map = [];
		foreach ($this->contributors() as $contributor) {
			foreach ($contributor->getSourceEntityClasses() as $class) {
				$map[$class][] = $contributor;
			}
		}

		return $this->entityClassMap = $map;
	}

	private function isPluginActive(?string $pluginSlug): bool
	{
		if (null === $pluginSlug || '' === $pluginSlug || 'core' === $pluginSlug) {
			return true;
		}

		return $this->activationChecker->isActive($pluginSlug);
	}

	/**
	 * @template T
	 *
	 * @param iterable<T> $items
	 *
	 * @return list<T>
	 */
	private function materialize(iterable $items): array
	{
		$out = [];
		foreach ($items as $item) {
			$out[] = $item;
		}

		return $out;
	}
}
