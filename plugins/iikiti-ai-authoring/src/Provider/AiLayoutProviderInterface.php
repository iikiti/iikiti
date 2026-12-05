<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ai_authoring.provider')]
interface AiLayoutProviderInterface
{
	public function supportsProvider(string $provider): bool;

	public function generateLayoutJson(LayoutPrompt $prompt, AiAuthoringConfig $config): ProviderResponse;

	public function testConnection(AiAuthoringConfig $config): void;
}
