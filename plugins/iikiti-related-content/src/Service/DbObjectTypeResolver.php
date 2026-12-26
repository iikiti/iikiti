<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;

/**
 * Resolves the lowercase discriminator string for any DbObject subtype.
 *
 * `DbObject::$type` is unmapped in Doctrine STI (`#[DiscriminatorColumn(name: 'type')]`)
 * so `$object->getType()` returns `null` on ORM-hydrated entities. This helper resolves
 * the discriminator reliably from Doctrine metadata, falling back to the
 * `#[DbObjectDiscriminator]` attribute or short class name.
 */
final class DbObjectTypeResolver
{
	/** @var array<class-string, string> */
	private static array $cache = [];

	public static function resolve(DbObject $object, ?EntityManagerInterface $entityManager = null): string
	{
		$class = $object::class;
		if (isset(self::$cache[$class])) {
			return self::$cache[$class];
		}

		$fromProp = $object->getType();
		if (is_string($fromProp) && '' !== trim($fromProp)) {
			return self::$cache[$class] = strtolower(trim($fromProp));
		}

		if (null !== $entityManager) {
			try {
				$metadata = $entityManager->getClassMetadata($class);
				$discriminator = $metadata->discriminatorValue;
				if (is_string($discriminator) && '' !== trim($discriminator)) {
					return self::$cache[$class] = strtolower(trim($discriminator));
				}
			} catch (\Throwable) {
				// Fall through to attribute / short-name resolution.
			}
		}

		$reflection = new \ReflectionClass($class);
		$attrs = $reflection->getAttributes(DbObjectDiscriminator::class);
		if ([] !== $attrs) {
			$instance = $attrs[0]->newInstance();
			if ('' !== trim($instance->value)) {
				return self::$cache[$class] = strtolower(trim($instance->value));
			}
		}

		return self::$cache[$class] = strtolower($reflection->getShortName());
	}
}
