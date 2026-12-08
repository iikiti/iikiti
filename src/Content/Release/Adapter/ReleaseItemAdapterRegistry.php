<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class ReleaseItemAdapterRegistry
{
	/** @var array<string, ReleaseItemAdapterInterface> */
	private array $byKey = [];

	/** @var array<string, ReleaseItemAdapterInterface> */
	private array $byTargetType = [];

	/**
	 * @param iterable<ReleaseItemAdapterInterface> $adapters
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.release_item_adapter')]
		iterable $adapters = [],
	) {
		foreach ($adapters as $adapter) {
			$key = strtolower(trim($adapter->getAdapterKey()));
			$this->byKey[$key] = $adapter;
			foreach ($adapter->getSupportedTargetTypes() as $type) {
				$this->byTargetType[strtolower(trim($type))] = $adapter;
			}
		}
	}

	public function getByKey(string $adapterKey): ?ReleaseItemAdapterInterface
	{
		return $this->byKey[strtolower(trim($adapterKey))] ?? null;
	}

	public function getForTargetType(string $targetType): ?ReleaseItemAdapterInterface
	{
		return $this->byTargetType[strtolower(trim($targetType))] ?? null;
	}

	/** @return list<ReleaseItemAdapterInterface> */
	public function all(): array
	{
		return array_values($this->byKey);
	}
}
