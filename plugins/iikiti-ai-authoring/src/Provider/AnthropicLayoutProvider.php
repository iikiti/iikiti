<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

/**
 * Anthropic (Claude) layout provider using forced single-tool structured JSON
 * output (`emit_block_layout`), with a fenced/unfenced JSON text fallback for
 * Anthropic-compatible proxies.
 */
final class AnthropicLayoutProvider extends AbstractHttpLayoutProvider implements AiJsonCompletionProviderInterface
{
	private const ANTHROPIC_VERSION = '2023-06-01';
	private const TOOL_NAME = 'emit_block_layout';

	public function supportsProvider(string $provider): bool
	{
		return AiAuthoringConfig::PROVIDER_ANTHROPIC === $provider;
	}

	public function generateLayoutJson(LayoutPrompt $prompt, AiAuthoringConfig $config): ProviderResponse
	{
		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/v1/messages',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 4096,
					'system' => $prompt->systemPrompt,
					'tools' => [[
						'name' => self::TOOL_NAME,
						'description' => 'Return the generated or refactored iikiti block layout.',
						'input_schema' => [
							'type' => 'object',
							'required' => ['nodes'],
							'properties' => [
								'nodes' => ['type' => 'array'],
								'summary' => ['type' => 'string'],
							],
						],
					]],
					'tool_choice' => [
						'type' => 'tool',
						'name' => self::TOOL_NAME,
					],
					'messages' => $this->buildChatMessages($prompt, includeSystem: false),
				],
			],
			$config,
		);

		$usage = [];
		if (is_array($decoded['usage'] ?? null)) {
			if (is_numeric($decoded['usage']['input_tokens'] ?? null)) {
				$usage['prompt_tokens'] = (int) $decoded['usage']['input_tokens'];
			}
			if (is_numeric($decoded['usage']['output_tokens'] ?? null)) {
				$usage['completion_tokens'] = (int) $decoded['usage']['output_tokens'];
			}
		}

		$blocks = $decoded['content'] ?? null;
		if (!is_array($blocks)) {
			throw new \RuntimeException('Anthropic response did not contain content blocks.');
		}

		// Primary path: structured `tool_use` block from forced tool_choice.
		foreach ($blocks as $block) {
			if (is_array($block) && 'tool_use' === ($block['type'] ?? null) && self::TOOL_NAME === ($block['name'] ?? null) && is_array($block['input'] ?? null)) {
				$rawJson = json_encode($block['input'], JSON_THROW_ON_ERROR);

				return new ProviderResponse($rawJson, $block['input'], $usage);
			}
		}

		// Fallback path: text block containing fenced or unfenced JSON.
		foreach ($blocks as $block) {
			if (is_array($block) && 'text' === ($block['type'] ?? null) && is_string($block['text'] ?? null) && '' !== trim($block['text'])) {
				$text = $block['text'];

				return new ProviderResponse($text, $this->decodeModelJson($text), $usage);
			}
		}

		throw new \RuntimeException('Anthropic response did not contain a tool_use or text payload.');
	}

	#[\Override]
	public function completeJson(
		string $systemPrompt,
		string $userPrompt,
		array $jsonSchema,
		AiAuthoringConfig $config,
	): ProviderResponse {
		$toolName = 'emit_json_result';
		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/v1/messages',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 1024,
					'system' => $systemPrompt,
					'tools' => [[
						'name' => $toolName,
						'description' => 'Return the structured JSON output.',
						'input_schema' => $jsonSchema,
					]],
					'tool_choice' => ['type' => 'tool', 'name' => $toolName],
					'messages' => [['role' => 'user', 'content' => $userPrompt]],
				],
			],
			$config,
		);

		$usage = [];
		if (is_array($decoded['usage'] ?? null)) {
			if (is_numeric($decoded['usage']['input_tokens'] ?? null)) {
				$usage['prompt_tokens'] = (int) $decoded['usage']['input_tokens'];
			}
			if (is_numeric($decoded['usage']['output_tokens'] ?? null)) {
				$usage['completion_tokens'] = (int) $decoded['usage']['output_tokens'];
			}
		}

		$blocks = $decoded['content'] ?? null;
		if (!is_array($blocks)) {
			throw new \RuntimeException('Anthropic response did not contain content blocks.');
		}
		foreach ($blocks as $block) {
			if (is_array($block) && 'tool_use' === ($block['type'] ?? null) && $toolName === ($block['name'] ?? null) && is_array($block['input'] ?? null)) {
				$rawJson = json_encode($block['input'], JSON_THROW_ON_ERROR);

				return new ProviderResponse($rawJson, $block['input'], $usage);
			}
		}
		foreach ($blocks as $block) {
			if (is_array($block) && 'text' === ($block['type'] ?? null) && is_string($block['text'] ?? null) && '' !== trim($block['text'])) {
				$text = $block['text'];

				return new ProviderResponse($text, $this->decodeModelJson($text), $usage);
			}
		}

		throw new \RuntimeException('Anthropic response did not contain a tool_use or text payload.');
	}

	public function testConnection(AiAuthoringConfig $config): void
	{
		$this->postJson(
			$config->resolvedEndpoint().'/v1/messages',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 16,
					'messages' => [['role' => 'user', 'content' => 'Reply with OK.']],
				],
			],
			$config,
			min(15, $config->timeoutSeconds),
		);
	}

	/**
	 * @return array<string,string>
	 */
	private function headers(AiAuthoringConfig $config): array
	{
		$headers = [
			'Content-Type' => 'application/json',
			'anthropic-version' => self::ANTHROPIC_VERSION,
		];
		if ('' !== $config->apiKey) {
			$headers['x-api-key'] = $config->apiKey;
		}

		return $headers;
	}
}
