<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;

final class GeminiEnrichmentProvider extends AbstractHttpEnrichmentProvider
{
	public function supportsProvider(string $provider): bool
	{
		return DamEnrichmentConfig::PROVIDER_GEMINI === $provider;
	}

	public function enrich(EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput
	{
		$parts = [['text' => $this->buildPrompt($input)]];
		if (null !== $input->imageBytes && '' !== $input->imageBytes && null !== $input->imageMimeType) {
			$parts[] = [
				'inlineData' => [
					'mimeType' => $input->imageMimeType,
					'data' => base64_encode($input->imageBytes),
				],
			];
		}

		$decoded = $this->postJson(
			$this->generateContentUrl($config),
			[
				'headers' => $this->headers($config),
				'json' => [
					'contents' => [['parts' => $parts]],
					'generationConfig' => [
						'responseMimeType' => 'application/json',
					],
				],
			],
			$config->timeoutSeconds,
		);

		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('Gemini enrichment response did not contain candidate text.');
		}

		return $this->parseEnrichmentJson($text, $input, $config);
	}

	public function extractOcrText(string $imageBytes, string $mimeType, DamEnrichmentConfig $config): ?string
	{
		if ('' === $imageBytes) {
			return null;
		}

		$decoded = $this->postJson(
			$this->generateContentUrl($config),
			[
				'headers' => $this->headers($config),
				'json' => [
					'contents' => [[
						'parts' => [
							['text' => $this->buildOcrPrompt()],
							['inlineData' => ['mimeType' => $mimeType, 'data' => base64_encode($imageBytes)]],
						],
					]],
				],
			],
			$config->timeoutSeconds,
		);

		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;

		return is_string($text) && '' !== trim($text) ? trim($text) : null;
	}

	public function testConnection(DamEnrichmentConfig $config): void
	{
		$this->postJson(
			$this->generateContentUrl($config),
			[
				'headers' => $this->headers($config),
				'json' => [
					'contents' => [[
						'parts' => [['text' => 'Reply with OK.']],
					]],
				],
			],
			min(15, $config->timeoutSeconds),
		);
	}

	private function generateContentUrl(DamEnrichmentConfig $config): string
	{
		$modelPath = str_starts_with($config->model, 'models/') ? $config->model : 'models/'.$config->model;

		return sprintf('%s/v1beta/%s:generateContent', $config->resolvedEndpoint(), $modelPath);
	}

	/**
	 * @return array<string,string>
	 */
	private function headers(DamEnrichmentConfig $config): array
	{
		if ('' === $config->apiKey) {
			throw new \RuntimeException('Gemini API key is required.');
		}

		return [
			'Content-Type' => 'application/json',
			'x-goog-api-key' => $config->apiKey,
		];
	}
}
