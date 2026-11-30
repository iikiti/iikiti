<?php

declare(strict_types=1);

namespace iikiti\CMS\Enum;

use Override;

/**
 * Abstract class to handle dynamically assigned enumerations.
 */
abstract class DynamicBackedEnumerator extends DynamicEnumerator implements DynamicBackedEnumInterface
{
	#[\Override]
	public static function from(int|string $value): EnumCase
	{
		$ref = new \ReflectionClass(static::class);

		return static::$cases[$value] ?? throw new \RuntimeException('"'.$value.'" is not a valid backing value for dynamic enum '.$ref->getShortName());
	}

	#[\Override]
	public static function tryFrom(int|string $value): ?EnumCase
	{
		return static::$cases[$value] ?? null;
	}

	#[\Override]
	public static function register(string $name, int|string|null $value = null): EnumCase
	{
		if (null === $value) {
			throw new \InvalidArgumentException('Value must be int or string, null given');
		}
		static::validateValue($name, $value);
		if (isset(self::$cases[$value])) {
			throw new \RuntimeException('Case with value "'.$value.'" already exists');
		} elseif (isset(self::$casesByName[$name])) {
			throw new \RuntimeException('Case with name "'.$name.'" already exists');
		}

		return self::$cases[$value] = self::$casesByName[$name] = new EnumCase($name, $value);
	}

	/**
	 * Hook for subclasses to validate the value before registration.
	 *
	 * The default implementation is a no-op. Subclasses (e.g. UserRoleEnum)
	 * override this to enforce naming conventions.
	 */
	protected static function validateValue(string $name, int|string $value): void
	{
	}
}
