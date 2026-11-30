<?php

declare(strict_types=1);

namespace iikiti\CMS\Enum;

/**
 * Ensures dynamically backed enumerations implement required methods.
 */
interface DynamicBackedEnumInterface
{
	public static function get(string $name): ?EnumCase;

	public static function register(string $name, int|string|null $value = null): EnumCase;

	public static function from(int|string $value): EnumCase;

	public static function tryFrom(int|string $value): ?EnumCase;

	public static function has(string|int $value): bool;

	public static function hasName(string $name): bool;
}
