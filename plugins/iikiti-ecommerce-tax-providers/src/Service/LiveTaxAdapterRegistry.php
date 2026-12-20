<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxAdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class LiveTaxAdapterRegistry
{
	/** @var array<string, LiveTaxAdapterInterface> */
	private array $adapters = [];

	/**
	 * @param iterable<LiveTaxAdapterInterface> $adapters
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.live_tax_adapter')]
		iterable $adapters,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
		foreach ($adapters as $adapter) {
			$this->adapters[strtolower(trim($adapter->getProviderCode()))] = $adapter;
		}
	}

	public function get(string $providerCode, ?Site $site = null): ?LiveTaxAdapterInterface
	{
		$code = strtolower(trim($providerCode));
		$adapter = $this->adapters[$code] ?? null;
		if (null === $adapter) {
			return null;
		}
		if (null !== $site && null !== $this->activationChecker) {
			if (!$this->activationChecker->isActiveForSite($adapter->getPluginSlug(), $site)) {
				return null;
			}
		}

		return $adapter;
	}

	/**
	 * @return list<LiveTaxAdapterInterface>
	 */
	public function all(): array
	{
		return array_values($this->adapters);
	}

	/**
	 * @return list<LiveTaxAdapterInterface>
	 */
	public function allActiveForSite(Site $site): array
	{
		$result = [];
		foreach ($this->adapters as $adapter) {
			if (null === $this->activationChecker || $this->activationChecker->isActiveForSite($adapter->getPluginSlug(), $site)) {
				$result[] = $adapter;
			}
		}

		return $result;
	}
}
