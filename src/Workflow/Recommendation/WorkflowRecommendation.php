<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Recommendation;

/**
 * Bounded, declarative workflow or policy modification recommendation
 * proposed by a plugin for admin/site-manager review.
 */
final readonly class WorkflowRecommendation
{
	/**
	 * @param list<array<string,mixed>> $operations
	 */
	public function __construct(
		public string $pluginSlug,
		public string $key,
		public string $title,
		public string $description,
		public string $rationale,
		public string $severity = 'recommended',
		public ?int $targetDefinitionId = null,
		public ?string $objectType = null,
		public array $operations = [],
	) {
	}
}
