<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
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
	 * @param string $schema the database schema to apply to the entities
	 */
	public function __construct(
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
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
