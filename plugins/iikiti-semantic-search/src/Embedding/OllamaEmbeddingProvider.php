<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;

/**
 * Embedding adapter for self-hosted Ollama servers (`/api/embed`).
 */
final class OllamaEmbeddingProvider extends AbstractHttpEmbeddingProvider
{
	public function getName(): string
	{
		return SemanticSearchConfig::PROVIDER_OLLAMA;
	}

	public function getLabel(): string
	{
		return 'Ollama (Self-Hosted)';
	}

	public function requiresApiKey(): bool
	{
		return false;
	}

	public function supportsVisionCaptioning(): bool
	{
		return true;
	}

	public function embedTexts(
		array $texts,
		SemanticSearchConfig $config,
		EmbeddingPurpose $purpose = EmbeddingPurpose::Document,
	): array {
		if ([] === $texts) {
			return [];
		}

		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		$url = $config->resolvedEndpoint().'/api/embed';
		$decoded = $this->postJson($url, [
			'headers' => $headers,
			'json' => [
				'model' => $config->model,
				'input' => $texts,
				'truncate' => true,
				'dimensions' => $config->dimensions,
			],
		], $config);

		$embeddings = $decoded['embeddings'] ?? null;
		if (!is_array($embeddings) || count($embeddings) !== count($texts)) {
			throw new EmbeddingProviderException('Ollama embedding response count mismatch.');
		}

		$vectors = [];
		foreach ($embeddings as $rawVector) {
			$vectors[] = $this->validateVector($rawVector, $config->dimensions);
		}

		return $vectors;
	}
}
