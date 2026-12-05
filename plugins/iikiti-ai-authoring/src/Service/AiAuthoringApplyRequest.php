<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AiAuthoringApplyRequest
{
	public function __construct(
		public string $proposalId,
		public string $contextType,
		public int $contextId,
		public ?string $ifMatchVersion = null,
		public ?string $contentLocale = null,
		public ?string $lockToken = null,
		public ?string $tabId = null,
	) {
	}
}
