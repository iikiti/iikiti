<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceShippingCarriers\Contract\ShippingCarrierAdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class CarrierAdapterRegistry
{
	/** @var array<string, ShippingCarrierAdapterInterface> */
	private array $adapters = [];

	/**
	 * @param iterable<ShippingCarrierAdapterInterface> $adapters
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.shipping_carrier_adapter')]
		iterable $adapters,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
		foreach ($adapters as $adapter) {
			$this->adapters[strtolower(trim($adapter->getCarrierCode()))] = $adapter;
		}
	}

	public function get(string $carrierCode, ?Site $site = null): ?ShippingCarrierAdapterInterface
	{
		$code = strtolower(trim($carrierCode));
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
	 * @return list<ShippingCarrierAdapterInterface>
	 */
	public function all(): array
	{
		return array_values($this->adapters);
	}

	/**
	 * @return list<ShippingCarrierAdapterInterface>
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
