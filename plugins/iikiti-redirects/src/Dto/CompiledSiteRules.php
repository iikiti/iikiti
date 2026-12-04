<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Dto;

/**
 * Pre-indexed per-site redirect rules snapshot stored in Symfony cache.
 */
final readonly class CompiledSiteRules
{
	/**
	 * @param array<string, array{id: int, actionType?: string, target: ?string, targetRoute?: ?string, controllerParams?: array<string, string|int|bool>|null, status: int, preserveQuery: bool}>         $exact
	 * @param list<array{id: int, actionType?: string, source: string, target: ?string, targetRoute?: ?string, controllerParams?: array<string, string|int|bool>|null, status: int, preserveQuery: bool}>  $prefix
	 * @param list<array{id: int, actionType?: string, pattern: string, target: ?string, targetRoute?: ?string, controllerParams?: array<string, string|int|bool>|null, status: int, preserveQuery: bool}> $regex
	 */
	public function __construct(
		public array $exact = [],
		public array $prefix = [],
		public array $regex = [],
	) {
	}

	public function isEmpty(): bool
	{
		return [] === $this->exact && [] === $this->prefix && [] === $this->regex;
	}
}
