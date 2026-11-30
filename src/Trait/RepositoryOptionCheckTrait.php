<?php

declare(strict_types=1);

namespace iikiti\CMS\Trait;

/**
 * Trait providing convenience methods for checking options, types, and
 * providing defaults.
 */
trait RepositoryOptionCheckTrait
{
	protected function _typeCheck_bool(mixed $value, bool $allowNull = true): bool
	{
		return is_bool($value) || (null === $value && $allowNull);
	}

	protected function _typeCheck_stringOrArray(mixed $value, bool $allowNull = true): bool
	{
		return (is_string($value) || is_array($value)) || (null === $value && $allowNull);
	}

	protected function _typeCheck_positiveInt(mixed $value, bool $allowNull = true): bool
	{
		return (is_int($value) && $value > 0) || (null === $value && $allowNull);
	}

	protected function _typeCheck_nullableDateTime(mixed $value, bool $allowNull = true): bool
	{
		return $value instanceof \DateTimeInterface || (null === $value && $allowNull);
	}

	protected function _typeCheck_stringList(mixed $value, bool $allowNull = true): bool
	{
		if (null === $value) {
			return $allowNull;
		}
		if (!is_array($value)) {
			return false;
		}
		foreach ($value as $item) {
			if (!is_string($item) || '' === trim($item)) {
				return false;
			}
		}

		return true;
	}

	protected function _typeCheck_user(mixed $value, bool $allowNull = true): bool
	{
		return $value instanceof \iikiti\CMS\Entity\Object\User || (null === $value && $allowNull);
	}

	/**
	 * @param array<string,mixed> $options
	 */
	protected static function _checkOption(
		string $key,
		array $options,
		?\Closure $typeCheck,
	): mixed {
		$default = static::_defaultOption($key);
		$value = $options[$key] ?? null;
		if (null !== $typeCheck && !$typeCheck($value)) {
			throw new \InvalidArgumentException('Type is incorrect for key: '.$key);
		}

		return $value ?? $default;
	}

	protected static function _defaultOption(string $key): bool|string|int|null
	{
		/** @var array<string,bool|string|int|null> $values */
		static $values = [
			'filterBySite' => true,
			'filterByPublished' => null,
			'publishedAt' => null,
			'publishStates' => null,
			'accessibleTo' => null,
			'includeRevisions' => false,
			'cache' => null,
			'cacheTTL' => null,
		];

		return $values[$key] ?? null;
	}
}
