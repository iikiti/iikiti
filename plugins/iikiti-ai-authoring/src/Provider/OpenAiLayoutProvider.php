<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

final class OpenAiLayoutProvider extends AbstractHttpLayoutProvider implements AiJsonCompletionProviderInterface
{
	public function supportsProvider(string $provider): bool
	{
		return AiAuthoringConfig::PROVIDER_OPENAI === $provider;
	}

	public function generateLayoutJson(LayoutPrompt $prompt, AiAuthoringConfig $config): ProviderResponse
	{
		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/chat/completions',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 4096,
					'response_format' => ['type' => 'json_object'],
					'messages' => $this->buildChatMessages($prompt, includeSystem: true),
				],
			],
			$config,
		);

		$text = $decoded['choices'][0]['message']['content'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('OpenAI response did not contain message content.');
		}

		$usage = [];
		if (is_array($decoded['usage'] ?? null)) {
			foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $k) {
				if (is_numeric($decoded['usage'][$k] ?? null)) {
					$usage[$k] = (int) $decoded['usage'][$k];
				}
			}
		}

		return new ProviderResponse($text, $this->decodeModelJson($text), $usage);
	}

	#[\Override]
	public function completeJson(
		string $systemPrompt,
		string $userPrompt,
		array $jsonSchema,
		AiAuthoringConfig $config,
	): ProviderResponse {
		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/chat/completions',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 1024,
					'response_format' => [] !== $jsonSchema ?
						['type' => 'json_schema', 'json_schema' => ['name' => 'json_result', 'strict' => true, 'schema' => $jsonSchema]] :
						['type' => 'json_object'],
					'messages' => [
						['role' => 'system', 'content' => $systemPrompt],
						['role' => 'user', 'content' => $userPrompt],
					],
				],
			],
			$config,
		);

		$text = $decoded['choices'][0]['message']['content'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('OpenAI response did not contain message content.');
		}

		$usage = [];
		if (is_array($decoded['usage'] ?? null)) {
			foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $k) {
				if (is_numeric($decoded['usage'][$k] ?? null)) {
					$usage[$k] = (int) $decoded['usage'][$k];
				}
			}
		}

		return new ProviderResponse($text, $this->decodeModelJson($text), $usage);
	}

	public function testConnection(AiAuthoringConfig $config): void
	{
		$this->postJson(
			$config->resolvedEndpoint().'/chat/completions',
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
		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		return $headers;
	}
}
