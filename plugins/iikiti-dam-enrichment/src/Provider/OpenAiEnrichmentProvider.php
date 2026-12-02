<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;

final class OpenAiEnrichmentProvider extends AbstractHttpEnrichmentProvider
{
	public function supportsProvider(string $provider): bool
	{
		return DamEnrichmentConfig::PROVIDER_OPENAI === $provider;
	}

	public function enrich(EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput
	{
		$content = [['type' => 'text', 'text' => $this->buildPrompt($input)]];
		if (null !== $input->imageBytes && '' !== $input->imageBytes && null !== $input->imageMimeType) {
			$content[] = [
				'type' => 'image_url',
				'image_url' => [
					'url' => sprintf('data:%s;base64,%s', $input->imageMimeType, base64_encode($input->imageBytes)),
				],
			];
		}

		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/chat/completions',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 1200,
					'response_format' => ['type' => 'json_object'],
					'messages' => [[
						'role' => 'user',
						'content' => $content,
					]],
				],
			],
			$config->timeoutSeconds,
		);

		$text = $decoded['choices'][0]['message']['content'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('OpenAI enrichment response did not contain message content.');
		}

		return $this->parseEnrichmentJson($text, $input, $config);
	}

	public function extractOcrText(string $imageBytes, string $mimeType, DamEnrichmentConfig $config): ?string
	{
		if ('' === $imageBytes) {
			return null;
		}

		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/chat/completions',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 2000,
					'messages' => [[
						'role' => 'user',
						'content' => [
							['type' => 'text', 'text' => $this->buildOcrPrompt()],
							[
								'type' => 'image_url',
								'image_url' => [
									'url' => sprintf('data:%s;base64,%s', $mimeType, base64_encode($imageBytes)),
								],
							],
						],
					]],
				],
			],
			$config->timeoutSeconds,
		);

		$text = $decoded['choices'][0]['message']['content'] ?? null;

		return is_string($text) && '' !== trim($text) ? trim($text) : null;
	}

	public function testConnection(DamEnrichmentConfig $config): void
	{
		$this->postJson(
			$config->resolvedEndpoint().'/chat/completions',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'max_tokens' => 16,
					'messages' => [[
						'role' => 'user',
						'content' => 'Reply with the single word OK.',
					]],
				],
			],
			min(15, $config->timeoutSeconds),
		);
	}

	/**
	 * @return array<string,string>
	 */
	private function headers(DamEnrichmentConfig $config): array
	{
		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		return $headers;
	}
}
