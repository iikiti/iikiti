<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use iikiti\CMS\Entity\DbObject;

/**
 * Safely reads string and positive-int property values from `DbObject::$properties`
 * without slicing plain strings with `[0]`.
 */
final class PropertyTextHelper
{
	public static function readString(DbObject $object, string $name): ?string
	{
		$prop = $object->getProperties()->get($name);
		if (null === $prop) {
			return null;
		}
		$value = $prop->getValue();
		if (is_string($value)) {
			$trimmed = trim($value);

			return '' !== $trimmed ? $trimmed : null;
		}
		if (is_array($value)) {
			// Handle LocalizedValue maps or indexed single-element arrays.
			foreach ($value as $entry) {
				if (is_string($entry) && '' !== trim($entry)) {
					return trim($entry);
				}
			}
		}

		return null;
	}

	public static function readPositiveInt(DbObject $object, string $name): ?int
	{
		$prop = $object->getProperties()->get($name);
		if (null === $prop) {
			return null;
		}
		$value = $prop->getValue();
		if (is_array($value)) {
			$value = reset($value);
		}

		return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
	}
}
