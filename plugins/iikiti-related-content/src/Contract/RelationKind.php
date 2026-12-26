<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

enum RelationKind: string
{
	case Related = 'related';
	case GoesWith = 'goes_with';

	public static function tryFromInput(?string $value): ?self
	{
		if (null === $value) {
			return null;
		}

		return self::tryFrom(strtolower(trim($value)));
	}
}
