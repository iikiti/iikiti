<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

final class OllamaLayoutProvider extends AbstractHttpLayoutProvider implements AiJsonCompletionProviderInterface
{
	public function supportsProvider(string $provider): bool
	{
		return AiAuthoringConfig::PROVIDER_OLLAMA === $provider;
	}

	public function generateLayoutJson(LayoutPrompt $prompt, AiAuthoringConfig $config): ProviderResponse
	{
		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/api/chat',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'format' => 'json',
					'stream' => false,
					'messages' => $this->buildChatMessages($prompt, includeSystem: true),
				],
			],
			$config,
		);

		$text = $decoded['message']['content'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('Ollama response did not contain message content.');
		}

		$usage = [];
		if (is_numeric($decoded['prompt_eval_count'] ?? null)) {
			$usage['prompt_tokens'] = (int) $decoded['prompt_eval_count'];
		}
		if (is_numeric($decoded['eval_count'] ?? null)) {
			$usage['completion_tokens'] = (int) $decoded['eval_count'];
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
			$config->resolvedEndpoint().'/api/chat',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'format' => [] !== $jsonSchema ? $jsonSchema : 'json',
					'stream' => false,
					'messages' => [
						['role' => 'system', 'content' => $systemPrompt],
						['role' => 'user', 'content' => $userPrompt],
					],
				],
			],
			$config,
		);

		$text = $decoded['message']['content'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('Ollama response did not contain message content.');
		}

		$usage = [];
		if (is_numeric($decoded['prompt_eval_count'] ?? null)) {
			$usage['prompt_tokens'] = (int) $decoded['prompt_eval_count'];
		}
		if (is_numeric($decoded['eval_count'] ?? null)) {
			$usage['completion_tokens'] = (int) $decoded['eval_count'];
		}

		return new ProviderResponse($text, $this->decodeModelJson($text), $usage);
	}

	public function testConnection(AiAuthoringConfig $config): void
	{
		$this->postJson(
			$config->resolvedEndpoint().'/api/chat',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'stream' => false,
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
