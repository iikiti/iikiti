<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;

/**
 * Embedding adapter for OpenAI and OpenAI-compatible endpoints (OpenAI, Azure
 * OpenAI, vLLM, LiteLLM, LM Studio, Mistral, etc.).
 */
final class OpenAiCompatibleEmbeddingProvider extends AbstractHttpEmbeddingProvider
{
	public function getName(): string
	{
		return SemanticSearchConfig::PROVIDER_OPENAI;
	}

	public function getLabel(): string
	{
		return 'OpenAI-Compatible';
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

		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		$body = [
			'model' => $config->model,
			'input' => $texts,
		];
		if ($config->dimensions > 0) {
			$body['dimensions'] = $config->dimensions;
		}

		$url = $config->resolvedEndpoint().'/embeddings';
		$decoded = $this->postJson($url, [
			'headers' => $headers,
			'json' => $body,
		], $config);

		$items = $decoded['data'] ?? null;
		if (!is_array($items) || count($items) !== count($texts)) {
			throw new EmbeddingProviderException('OpenAI-Compatible embedding response count mismatch.');
		}

		usort(
			$items,
			static fn (mixed $a, mixed $b): int => (int) ($a['index'] ?? 0) <=> (int) ($b['index'] ?? 0),
		);

		$vectors = [];
		foreach ($items as $item) {
			$vectors[] = $this->validateVector($item['embedding'] ?? null, $config->dimensions);
		}

		return $vectors;
	}
}
