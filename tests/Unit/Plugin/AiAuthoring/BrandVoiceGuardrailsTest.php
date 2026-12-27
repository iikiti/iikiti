<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\AiAuthoring;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\AiAuthoring\Prompt\LayoutPromptBuilder;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use PHPUnit\Framework\TestCase;

final class BrandVoiceGuardrailsTest extends TestCase
{
	public function testLayoutPromptBuilderIncludesBrandVoiceGuardrailsInSystemPrompt(): void
	{
		$builder = new LayoutPromptBuilder();
		$config = new AiAuthoringConfig(enabled: true);
		$guardrails = 'Formality: formal. Terminology rules: "leverage" -> "use".';

		$prompt = $builder->build(
			mode: LayoutPromptBuilder::MODE_APPEND_REGION,
			userPrompt: 'Create a hero banner.',
			regionId: 'main',
			blockSchemas: [],
			themeTokens: [],
			reusableBlocks: [],
			config: $config,
			brandVoiceGuardrails: $guardrails,
		);

		self::assertStringContainsString('SITE BRAND VOICE, TERMINOLOGY & REGULATORY GUARDRAILS (editorial preferences only', $prompt->systemPrompt);
		self::assertStringContainsString('<brand_voice_guardrails>', $prompt->systemPrompt);
		self::assertStringContainsString($guardrails, $prompt->systemPrompt);
		self::assertStringNotContainsString($guardrails, $prompt->userPrompt);
	}

	public function testLayoutPromptBuilderOmitsSectionWhenGuardrailsNull(): void
	{
		$builder = new LayoutPromptBuilder();
		$config = new AiAuthoringConfig(enabled: true);

		$prompt = $builder->build(
			mode: LayoutPromptBuilder::MODE_APPEND_REGION,
			userPrompt: 'Create a hero banner.',
			regionId: 'main',
			blockSchemas: [],
			themeTokens: [],
			reusableBlocks: [],
			config: $config,
			brandVoiceGuardrails: null,
		);

		self::assertStringNotContainsString('SITE BRAND VOICE, TERMINOLOGY & REGULATORY GUARDRAILS:', $prompt->systemPrompt);
	}
}
