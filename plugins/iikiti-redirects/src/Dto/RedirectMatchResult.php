<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Dto;

use iikiti\Extension\Redirects\Entity\RedirectRule;

final readonly class RedirectMatchResult
{
	/**
	 * @param array<string, string|int|bool>|null $controllerParams
	 */
	public function __construct(
		public int $ruleId,
		public string $matchType,
		public int $statusCode,
		public ?string $location,
		public string $actionType = RedirectRule::ACTION_REDIRECT,
		public ?string $targetRoute = null,
		public ?array $controllerParams = null,
	) {
	}
}
