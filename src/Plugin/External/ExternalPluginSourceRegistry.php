<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External;

use iikiti\CMS\Plugin\Exception\PluginException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class ExternalPluginSourceRegistry
{
	/** @var array<string, ExternalPluginSourceProviderInterface> */
	private array $providers = [];

	/**
	 * @param iterable<ExternalPluginSourceProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.plugin_external_source_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$this->providers[$provider->getKey()] = $provider;
		}
	}

	public function has(string $key): bool
	{
		return isset($this->providers[$key]);
	}

	public function get(string $key): ExternalPluginSourceProviderInterface
	{
		if (!isset($this->providers[$key])) {
			throw new PluginException(sprintf('Unknown external plugin source provider "%s".', $key));
		}

		return $this->providers[$key];
	}

	/**
	 * @return array<string, ExternalPluginSourceProviderInterface>
	 */
	public function all(): array
	{
		return $this->providers;
	}
}
