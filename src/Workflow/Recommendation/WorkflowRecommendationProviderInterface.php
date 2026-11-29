<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Recommendation;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('workflow.recommendation_provider')]
interface WorkflowRecommendationProviderInterface
{
	public function getPluginSlug(): string;

	/** @return iterable<WorkflowRecommendation> */
	public function getRecommendations(WorkflowRecommendationContext $context): iterable;
}
