<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

final class GeminiLayoutProvider extends AbstractHttpLayoutProvider implements AiJsonCompletionProviderInterface
{
	public function supportsProvider(string $provider): bool
	{
		return AiAuthoringConfig::PROVIDER_GEMINI === $provider;
	}

	public function generateLayoutJson(LayoutPrompt $prompt, AiAuthoringConfig $config): ProviderResponse
	{
		$contents = [
			['role' => 'user', 'parts' => [['text' => $prompt->userPrompt]]],
		];
		foreach ($prompt->repairMessages as $msg) {
			$contents[] = [
				'role' => 'assistant' === $msg['role'] ? 'model' : 'user',
				'parts' => [['text' => $msg['content']]],
			];
		}

		$decoded = $this->postJson(
			$this->endpointUrl($config),
			[
				'headers' => $this->headers($config),
				'json' => [
					'systemInstruction' => ['parts' => [['text' => $prompt->systemPrompt]]],
					'contents' => $contents,
					'generationConfig' => [
						'responseMimeType' => 'application/json',
						'maxOutputTokens' => 4096,
					],
				],
			],
			$config,
		);

		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('Gemini response did not contain candidate text.');
		}

		$usage = [];
		if (is_array($decoded['usageMetadata'] ?? null)) {
			if (is_numeric($decoded['usageMetadata']['promptTokenCount'] ?? null)) {
				$usage['prompt_tokens'] = (int) $decoded['usageMetadata']['promptTokenCount'];
			}
			if (is_numeric($decoded['usageMetadata']['candidatesTokenCount'] ?? null)) {
				$usage['completion_tokens'] = (int) $decoded['usageMetadata']['candidatesTokenCount'];
			}
			if (is_numeric($decoded['usageMetadata']['totalTokenCount'] ?? null)) {
				$usage['total_tokens'] = (int) $decoded['usageMetadata']['totalTokenCount'];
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
			$this->endpointUrl($config),
			[
				'headers' => $this->headers($config),
				'json' => [
					'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
					'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
					'generationConfig' => array_merge(
						[
							'responseMimeType' => 'application/json',
							'maxOutputTokens' => 1024,
						],
						[] !== $jsonSchema ? ['responseSchema' => $jsonSchema] : [],
					),
				],
			],
			$config,
		);

		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('Gemini response did not contain candidate text.');
		}

		$usage = [];
		if (is_array($decoded['usageMetadata'] ?? null)) {
			if (is_numeric($decoded['usageMetadata']['promptTokenCount'] ?? null)) {
				$usage['prompt_tokens'] = (int) $decoded['usageMetadata']['promptTokenCount'];
			}
			if (is_numeric($decoded['usageMetadata']['candidatesTokenCount'] ?? null)) {
				$usage['completion_tokens'] = (int) $decoded['usageMetadata']['candidatesTokenCount'];
			}
			if (is_numeric($decoded['usageMetadata']['totalTokenCount'] ?? null)) {
				$usage['total_tokens'] = (int) $decoded['usageMetadata']['totalTokenCount'];
			}
		}

		return new ProviderResponse($text, $this->decodeModelJson($text), $usage);
	}

	public function testConnection(AiAuthoringConfig $config): void
	{
		$this->postJson(
			$this->endpointUrl($config),
			[
				'headers' => $this->headers($config),
				'json' => [
					'contents' => [['role' => 'user', 'parts' => [['text' => 'Reply with OK.']]]],
					'generationConfig' => ['maxOutputTokens' => 16],
				],
			],
			$config,
			min(15, $config->timeoutSeconds),
		);
	}

	private function endpointUrl(AiAuthoringConfig $config): string
	{
		return sprintf('%s/v1beta/models/%s:generateContent', $config->resolvedEndpoint(), rawurlencode($config->model));
	}

	/**
	 * @return array<string,string>
	 */
	private function headers(AiAuthoringConfig $config): array
	{
		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['x-goog-api-key'] = $config->apiKey;
		}

		return $headers;
	}
}
