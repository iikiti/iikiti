<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Map;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class DirectoryMapProviderRegistry
{
	/** @var array<string,DirectoryMapProviderInterface> */
	private array $providers;

	/**
	 * @param iterable<DirectoryMapProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.directory.map_provider')]
		iterable $providers = [],
	) {
		$map = [];
		foreach ($providers as $provider) {
			$map[$provider->getKey()] = $provider;
		}
		$this->providers = $map;
	}

	public function get(string $key): ?DirectoryMapProviderInterface
	{
		return $this->providers[$key] ?? $this->providers['osm_leaflet'] ?? null;
	}

	/** @return list<array{key:string,label:string,consentServiceKey:string,externalOrigins:list<string>}> */
	public function listDescriptors(): array
	{
		$out = [];
		foreach ($this->providers as $p) {
			$out[] = [
				'key' => $p->getKey(),
				'label' => $p->getLabel(),
				'consentServiceKey' => $p->getConsentServiceKey(),
				'externalOrigins' => $p->getExternalOrigins(),
			];
		}

		return $out;
	}
}
