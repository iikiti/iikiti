<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use iikiti\CMS\Doctrine\Attribute\SiteScopedTable;
use iikiti\CMS\Runtime\ApplicationRole;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Doctrine event listener to dynamically set the database schema for entities.
 *
 * This listener intercepts the metadata loading process and applies a schema
 * configuration to entities that are part of the application's domain,
 * allowing the schema to be defined in the environment configuration rather
 * than being hard-coded in entity annotations.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final class SchemaListener
{
	/**
	 * @param string $schema          the database schema to apply to the entities
	 * @param string $applicationRole the immutable deployment role from env
	 * @param int    $boundSiteId     the immutable site ID bound to a `site_runtime` process (0 when unbound)
	 */
	public function __construct(
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
		#[Autowire('%control_plane_site_id%')]
		private readonly int $boundSiteId = 0,
	) {
	}

	/**
	 * Handles the loadClassMetadata event to dynamically set the entity schema.
	 *
	 * @param LoadClassMetadataEventArgs $args the event arguments
	 */
	public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
	{
		$metadata = $args->getClassMetadata();

		if (false === $this->isAppEntity($metadata)) {
			return;
		}

		if ('' !== $this->schema && !$metadata->isMappedSuperclass && !isset($metadata->table['schema'])) {
			$metadata->table['schema'] = $this->schema;
		}

		$this->applySiteTablePrefix($metadata);
	}

	/**
	 * Prefixes `#[SiteScopedTable]` entity tables and their ManyToMany join tables
	 * with `site_{id}_` on isolated `site_runtime` processes using the compile-time
	 * `CONTROL_PLANE_SITE_ID` env value so Symfony prod metadata caching stays safe.
	 *
	 * @param ClassMetadata<object> $metadata
	 */
	private function applySiteTablePrefix(ClassMetadata $metadata): void
	{
		if (ApplicationRole::SiteRuntime->value !== $this->applicationRole || $this->boundSiteId <= 0 || $metadata->isMappedSuperclass) {
			return;
		}

		$reflection = $metadata->getReflectionClass();
		$attributes = $reflection->getAttributes(SiteScopedTable::class);
		if ([] === $attributes) {
			return;
		}

		$attribute = $attributes[0]->newInstance();
		$rawBase = '' !== $attribute->baseName ? $attribute->baseName : $metadata->getTableName();
		$baseName = SiteTableRegistry::stripSitePrefix($rawBase);
		$prefixed = SiteTableRegistry::formatSiteTableName($baseName, $this->boundSiteId);

		$table = ['name' => $prefixed];
		if (isset($metadata->table['schema'])) {
			$table['schema'] = $metadata->table['schema'];
		}
		$metadata->setPrimaryTable($table);

		foreach ($metadata->associationMappings as $fieldName => $mapping) {
			if (ClassMetadata::MANY_TO_MANY !== ($mapping['type'] ?? null) || !isset($mapping['joinTable']['name'])) {
				continue;
			}
			$joinBase = SiteTableRegistry::stripSitePrefix((string) $mapping['joinTable']['name']);
			$mapping['joinTable']['name'] = SiteTableRegistry::formatSiteTableName($joinBase, $this->boundSiteId);
			$metadata->associationMappings[$fieldName] = $mapping;
		}
	}

	/**
	 * Determines if the entity is part of the application's domain.
	 *
	 * @param ClassMetadata<object> $metadata the entity metadata
	 *
	 * @return bool true if the entity is an application entity, false otherwise
	 */
	private function isAppEntity(ClassMetadata $metadata): bool
	{
		// First-party entities may live in any `iikiti\CMS\<domain>\Entity\`
		// or `iikiti\Extension\<plugin>\Entity\` namespace.
		return (str_starts_with($metadata->getName(), 'iikiti\\CMS\\') || str_starts_with($metadata->getName(), 'iikiti\\Extension\\')) &&
			str_contains($metadata->getName(), '\\Entity\\');
	}
}
