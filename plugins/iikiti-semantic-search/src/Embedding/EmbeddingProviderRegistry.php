<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class EmbeddingProviderRegistry
{
	/** @var array<string,EmbeddingProviderInterface> */
	private array $providers = [];

	/**
	 * @param iterable<EmbeddingProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.semantic_search.embedding_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$this->providers[$provider->getName()] = $provider;
		}
	}

	public function get(string $name): ?EmbeddingProviderInterface
	{
		return $this->providers[$name] ?? null;
	}

	public function resolve(string $name): EmbeddingProviderInterface
	{
		return $this->providers[$name] ??
			throw new EmbeddingProviderException(sprintf('Unknown embedding provider "%s".', $name));
	}

	/**
	 * @return list<array{name:string,label:string,requiresApiKey:bool,supportsVisionCaptioning:bool}>
	 */
	public function describe(): array
	{
		$described = [];
		foreach ($this->providers as $provider) {
			$described[] = [
				'name' => $provider->getName(),
				'label' => $provider->getLabel(),
				'requiresApiKey' => $provider->requiresApiKey(),
				'supportsVisionCaptioning' => $provider->supportsVisionCaptioning(),
			];
		}

		return $described;
	}
}
