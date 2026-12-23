<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Service;

use iikiti\CMS\Geo\GeoLocation;

/**
 * Immutable snapshot of visitor targeting signals for personalization rule evaluation.
 */
final readonly class VisitorContext
{
	/**
	 * @param list<int>               $userGroupIds
	 * @param array<string, string>   $utm
	 * @param array<string, bool|int> $ecommerce
	 */
	public function __construct(
		public ?int $userId = null,
		public array $userGroupIds = [],
		public string $locale = 'en',
		public array $utm = [],
		public array $ecommerce = [],
		public ?GeoLocation $geo = null,
	) {
	}
}
