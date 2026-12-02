<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;

final class OllamaEnrichmentProvider extends AbstractHttpEnrichmentProvider
{
	public function supportsProvider(string $provider): bool
	{
		return DamEnrichmentConfig::PROVIDER_OLLAMA === $provider;
	}

	public function enrich(EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput
	{
		$payload = [
			'model' => $config->model,
			'prompt' => $this->buildPrompt($input),
			'format' => 'json',
			'stream' => false,
		];
		if (null !== $input->imageBytes && '' !== $input->imageBytes) {
			$payload['images'] = [base64_encode($input->imageBytes)];
		}

		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/api/generate',
			[
				'headers' => $this->headers($config),
				'json' => $payload,
			],
			$config->timeoutSeconds,
		);

		$text = $decoded['response'] ?? null;
		if (!is_string($text) || '' === trim($text)) {
			throw new \RuntimeException('Ollama enrichment response did not contain output.');
		}

		return $this->parseEnrichmentJson($text, $input, $config);
	}

	public function extractOcrText(string $imageBytes, string $mimeType, DamEnrichmentConfig $config): ?string
	{
		if ('' === $imageBytes) {
			return null;
		}

		$decoded = $this->postJson(
			$config->resolvedEndpoint().'/api/generate',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'prompt' => $this->buildOcrPrompt(),
					'images' => [base64_encode($imageBytes)],
					'stream' => false,
				],
			],
			$config->timeoutSeconds,
		);

		$text = $decoded['response'] ?? null;

		return is_string($text) && '' !== trim($text) ? trim($text) : null;
	}

	public function testConnection(DamEnrichmentConfig $config): void
	{
		$this->postJson(
			$config->resolvedEndpoint().'/api/generate',
			[
				'headers' => $this->headers($config),
				'json' => [
					'model' => $config->model,
					'prompt' => 'Reply with OK.',
					'stream' => false,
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
