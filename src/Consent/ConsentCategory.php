<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Standard consent category identifiers and slug validation.
 */
final class ConsentCategory
{
	public const NECESSARY = 'necessary';
	public const FUNCTIONAL = 'functional';
	public const ANALYTICS = 'analytics';
	public const MARKETING = 'marketing';
	public const EMBEDDED_MEDIA = 'embedded_media';

	public const SLUG_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

	/** @var list<string> */
	public const STANDARD_CATEGORIES = [
		self::NECESSARY,
		self::FUNCTIONAL,
		self::ANALYTICS,
		self::MARKETING,
		self::EMBEDDED_MEDIA,
	];

	public static function isValid(string $category): bool
	{
		return 1 === preg_match(self::SLUG_PATTERN, $category);
	}
}
