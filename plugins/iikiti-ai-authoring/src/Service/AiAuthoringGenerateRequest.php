<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AiAuthoringGenerateRequest
{
	/**
	 * @param list<string>|null $allowedRegionTypes
	 */
	public function __construct(
		public string $contextType,
		public int $contextId,
		public string $regionId,
		public string $mode,
		public string $prompt,
		public ?string $targetBlockId = null,
		public ?string $contentLocale = null,
		public ?string $refinementNote = null,
		public ?array $allowedRegionTypes = null,
	) {
	}
}
