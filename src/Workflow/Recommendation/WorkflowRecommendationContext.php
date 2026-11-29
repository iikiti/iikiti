<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Recommendation;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;

final readonly class WorkflowRecommendationContext
{
	/**
	 * @param list<WorkflowDefinition> $definitions
	 */
	public function __construct(
		public ?Site $site,
		public array $definitions,
	) {
	}
}
