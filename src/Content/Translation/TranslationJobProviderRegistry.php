<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Translation;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class TranslationJobProviderRegistry
{
	/** @var array<string,TranslationJobProviderInterface> */
	private array $providers = [];

	/**
	 * @param iterable<TranslationJobProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.translation_job_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$this->providers[$provider->getKey()] = $provider;
		}
	}

	public function get(string $key): ?TranslationJobProviderInterface
	{
		return $this->providers[$key] ?? null;
	}

	/** @return list<array{key:string,label:string}> */
	public function listMetadata(): array
	{
		$out = [];
		foreach ($this->providers as $provider) {
			$out[] = [
				'key' => $provider->getKey(),
				'label' => $provider->getLabel(),
			];
		}

		return $out;
	}
}
