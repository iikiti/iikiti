<?php

declare(strict_types=1);

namespace iikiti\CMS\Query\Exception;

/**
 * Raised when a table definition or provider registration is invalid or collides.
 */
final class TableRegistrationException extends QueryBuilderException
{
	public static function duplicateTable(string $tableName, string $existingOwner, string $newOwner): self
	{
		return new self(sprintf(
			'Table "%s" is already registered by "%s" and cannot be re-registered by "%s".',
			$tableName,
			$existingOwner,
			$newOwner,
		));
	}

	public static function reservedCoreOwner(string $tableName, string $providerClass): self
	{
		return new self(sprintf(
			'Provider "%s" cannot register table "%s" with reserved owner "core".',
			$providerClass,
			$tableName,
		));
	}

	public static function foreignKeyCycle(string $tableName): self
	{
		return new self(sprintf(
			'Circular foreign-key dependency detected among exportable tables involving "%s".',
			$tableName,
		));
	}
}
