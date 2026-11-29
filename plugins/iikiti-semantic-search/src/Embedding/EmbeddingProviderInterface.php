<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contract for pluggable text embedding providers.
 */
#[AutoconfigureTag('iikiti.semantic_search.embedding_provider')]
interface EmbeddingProviderInterface
{
	public function getName(): string;

	public function getLabel(): string;

	public function requiresApiKey(): bool;

	public function supportsVisionCaptioning(): bool;

	/**
	 * Generate normalized embedding vectors for the given input strings.
	 *
	 * @param list<string> $texts
	 *
	 * @return list<list<float>>
	 *
	 * @throws EmbeddingProviderException
	 */
	public function embedTexts(
		array $texts,
		SemanticSearchConfig $config,
		EmbeddingPurpose $purpose = EmbeddingPurpose::Document,
	): array;
}
