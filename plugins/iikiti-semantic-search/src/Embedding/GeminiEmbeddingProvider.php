<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;

/**
 * Embedding adapter for Google Gemini (`embedContent` / `batchEmbedContents`).
 *
 * API credentials are transmitted strictly via the `x-goog-api-key` HTTP header,
 * never in URL query strings.
 */
final class GeminiEmbeddingProvider extends AbstractHttpEmbeddingProvider
{
	public function getName(): string
	{
		return SemanticSearchConfig::PROVIDER_GEMINI;
	}

	public function getLabel(): string
	{
		return 'Google Gemini';
	}

	public function requiresApiKey(): bool
	{
		return true;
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
		if ('' === $config->apiKey) {
			throw new EmbeddingProviderException('Google Gemini embedding API key is missing.');
		}

		$modelPath = str_starts_with($config->model, 'models/') ? $config->model : 'models/'.$config->model;
		$taskType = EmbeddingPurpose::Query === $purpose ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT';
		$headers = [
			'Content-Type' => 'application/json',
			'x-goog-api-key' => $config->apiKey,
		];

		if (1 === count($texts)) {
			$url = sprintf('%s/v1beta/%s:embedContent', $config->resolvedEndpoint(), $modelPath);
			$decoded = $this->postJson($url, [
				'headers' => $headers,
				'json' => [
					'model' => $modelPath,
					'content' => ['parts' => [['text' => $texts[0]]]],
					'taskType' => $taskType,
					'outputDimensionality' => $config->dimensions,
				],
			], $config);

			return [$this->validateVector($decoded['embedding']['values'] ?? null, $config->dimensions)];
		}

		$url = sprintf('%s/v1beta/%s:batchEmbedContents', $config->resolvedEndpoint(), $modelPath);
		$requests = [];
		foreach ($texts as $text) {
			$requests[] = [
				'model' => $modelPath,
				'content' => ['parts' => [['text' => $text]]],
				'taskType' => $taskType,
				'outputDimensionality' => $config->dimensions,
			];
		}

		$decoded = $this->postJson($url, [
			'headers' => $headers,
			'json' => ['requests' => $requests],
		], $config);

		$embeddings = $decoded['embeddings'] ?? null;
		if (!is_array($embeddings) || count($embeddings) !== count($texts)) {
			throw new EmbeddingProviderException('Google Gemini batch embedding response count mismatch.');
		}

		$vectors = [];
		foreach ($embeddings as $item) {
			$vectors[] = $this->validateVector($item['values'] ?? null, $config->dimensions);
		}

		return $vectors;
	}
}
