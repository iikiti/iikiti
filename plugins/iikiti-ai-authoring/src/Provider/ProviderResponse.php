<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ProviderResponse
{
	/**
	 * @param array<string,mixed> $decoded
	 * @param array<string,int>   $usage
	 */
	public function __construct(
		public string $rawJson,
		public array $decoded,
		public array $usage = [],
	) {
	}
}
