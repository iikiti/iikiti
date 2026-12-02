<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\UnknownDbObject;
use iikiti\CMS\Plugin\DbObjectSubtypeProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Registry of all publishable DbObject subtypes and `site_home`, combining
 * tagged {@see ContentPublishingTypeProviderInterface} providers and
 * `#[PublishableObject]` attributes on core and plugin DbObject classes.
 */
final class ContentPublishingTypeRegistry
{
	/** @var array<string, ContentPublishingTypeDefinition>|null */
	private ?array $byType = null;

	/** @var array<class-string<DbObject>, ContentPublishingTypeDefinition>|null */
	private ?array $byClass = null;

	/**
	 * @param iterable<ContentPublishingTypeProviderInterface> $providers
	 * @param iterable<DbObjectSubtypeProviderInterface>       $subtypeProviders
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.content_publishing_type')]
		private readonly iterable $providers = [],
		#[AutowireIterator('iikiti.cms.db_object_subtype')]
		private readonly iterable $subtypeProviders = [],
		private readonly ?EntityManagerInterface $entityManager = null,
	) {
	}

	public function get(string $objectType): ?ContentPublishingTypeDefinition
	{
		$this->boot();

		return $this->byType[strtolower(trim($objectType))] ?? null;
	}

	public function has(string $objectType): bool
	{
		return null !== $this->get($objectType);
	}

	/**
	 * Resolve the publishing type definition for a concrete DbObject instance.
	 * Note: `Site` is only treated as `site_home` when explicitly requested via
	 * `objectType = 'site_home'`, never by class alone (since `Site` rows keep
	 * `is_published = NULL`).
	 */
	public function forObject(DbObject $object, ?string $explicitType = null): ?ContentPublishingTypeDefinition
	{
		if ($object instanceof UnknownDbObject) {
			return null;
		}
		if (null !== $explicitType && '' !== trim($explicitType)) {
			$normalized = $this->normalizeTypeAlias($explicitType);

			return $this->get($normalized);
		}
		if ($object instanceof Site) {
			return null;
		}
		$this->boot();

		if (isset($this->byClass[$object::class])) {
			return $this->byClass[$object::class];
		}
		foreach ($this->byClass ?? [] as $className => $definition) {
			if (is_a($object, $className)) {
				return $definition;
			}
		}
		$discriminator = $object->getType();
		if (is_string($discriminator) && '' !== trim($discriminator)) {
			return $this->get($discriminator);
		}

		return null;
	}

	public function normalizeTypeAlias(string $type): string
	{
		$normalized = strtolower(trim($type));

		return match ($normalized) {
			'object' => 'page',
			'reusable_block' => 'reusableblock',
			'digitalasset' => 'digital_asset',
			default => $normalized,
		};
	}

	/** @return array<string, ContentPublishingTypeDefinition> */
	public function all(): array
	{
		$this->boot();

		return $this->byType ?? [];
	}

	private function boot(): void
	{
		if (null !== $this->byType) {
			return;
		}

		$byType = [];
		$byClass = [];

		foreach ($this->providers as $provider) {
			foreach ($provider->getPublishingTypes() as $definition) {
				if (!$definition->enabled) {
					continue;
				}
				$key = strtolower(trim($definition->objectType));
				$byType[$key] = $definition;
				if (null !== $definition->entityClass && Site::class !== $definition->entityClass) {
					$byClass[$definition->entityClass] = $definition;
				}
			}
		}

		foreach ($this->subtypeProviders as $subtypeProvider) {
			foreach ($subtypeProvider->getDbObjectSubtypes() as $discriminator => $className) {
				if (!is_subclass_of($className, DbObject::class)) {
					continue;
				}
				$definition = $this->fromAttribute($className, $discriminator);
				if (null === $definition || !$definition->enabled) {
					continue;
				}
				$key = strtolower(trim($definition->objectType));
				$byType[$key] ??= $definition;
				$byClass[$className] ??= $definition;
			}
		}

		if (null !== $this->entityManager) {
			try {
				$dbObjectMeta = $this->entityManager->getClassMetadata(DbObject::class);
				foreach ($dbObjectMeta->discriminatorMap as $discriminator => $className) {
					if (Site::class === $className || !is_subclass_of($className, DbObject::class)) {
						continue;
					}
					if (isset($byClass[$className])) {
						continue;
					}
					$definition = $this->fromAttribute($className, (string) $discriminator);
					if (null === $definition || !$definition->enabled) {
						continue;
					}
					$key = strtolower(trim($definition->objectType));
					$byType[$key] ??= $definition;
					$byClass[$className] ??= $definition;
				}
			} catch (\Throwable) {
			}
		}

		$this->byType = $byType;
		$this->byClass = $byClass;
	}

	/** @param class-string<DbObject> $className */
	private function fromAttribute(string $className, string $discriminator): ?ContentPublishingTypeDefinition
	{
		$ref = new \ReflectionClass($className);
		$attrs = $ref->getAttributes(PublishableObject::class);
		if ([] === $attrs) {
			return null;
		}
		/** @var PublishableObject $attr */
		$attr = $attrs[0]->newInstance();
		$shortName = $ref->getShortName();

		return new ContentPublishingTypeDefinition(
			objectType: strtolower(trim($discriminator)),
			entityClass: $className,
			label: $shortName,
			permissionObjectType: $attr->permissionObjectType ?? $shortName,
			supportsUnpublish: $attr->supportsUnpublish,
			publishOnCreate: $attr->publishOnCreate,
			supportsPreview: true,
			defaultWorkflowKey: $attr->defaultWorkflowKey,
			enabled: $attr->enabled,
		);
	}
}
