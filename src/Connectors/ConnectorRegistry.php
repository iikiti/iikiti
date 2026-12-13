<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class ConnectorRegistry
{
	/** @var array<string, ConnectorInterface> */
	private array $connectors = [];

	/** @param iterable<ConnectorInterface> $connectors */
	public function __construct(
		#[AutowireIterator('iikiti.connector')]
		iterable $connectors = [],
	) {
		foreach ($connectors as $connector) {
			$this->connectors[$connector->getKey()] = $connector;
		}
	}

	public function has(string $key): bool
	{
		return isset($this->connectors[$key]);
	}

	public function get(string $key): ConnectorInterface
	{
		if (!isset($this->connectors[$key])) {
			throw new \InvalidArgumentException(sprintf('Unknown connector "%s".', $key));
		}

		return $this->connectors[$key];
	}

	/** @return list<ConnectorInterface> */
	public function all(): array
	{
		return array_values($this->connectors);
	}
}
