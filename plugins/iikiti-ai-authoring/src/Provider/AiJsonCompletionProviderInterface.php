<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

/**
 * Optional SPI for AI providers that support bounded JSON completion.
 * Kept separate from `AiLayoutProviderInterface` so third-party layout
 * providers remain backward compatible.
 */
interface AiJsonCompletionProviderInterface
{
	/**
	 * @param array<string, mixed> $jsonSchema
	 */
	public function completeJson(
		string $systemPrompt,
		string $userPrompt,
		array $jsonSchema,
		AiAuthoringConfig $config,
	): ProviderResponse;
}
