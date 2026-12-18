<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Driver;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class ImporterDriverRegistry
{
	/** @var array<string, ImporterDriverInterface> */
	private array $drivers = [];

	/** @param iterable<ImporterDriverInterface> $drivers */
	public function __construct(
		#[AutowireIterator('iikiti.importer.driver')]
		iterable $drivers,
	) {
		foreach ($drivers as $driver) {
			$this->drivers[$driver->getKey()] = $driver;
		}
	}

	/** @return list<ImporterDriverInterface> */
	public function all(): array
	{
		return array_values($this->drivers);
	}

	public function has(string $key): bool
	{
		return isset($this->drivers[$key]);
	}

	public function get(string $key): ImporterDriverInterface
	{
		if (!isset($this->drivers[$key])) {
			throw new \InvalidArgumentException(sprintf('Unknown importer driver "%s".', $key));
		}

		return $this->drivers[$key];
	}

	/** @return list<array<string, mixed>> */
	public function describe(): array
	{
		$out = [];
		foreach ($this->drivers as $driver) {
			$out[] = [
				'key' => $driver->getKey(),
				'label' => $driver->getLabel(),
				'description' => $driver->getDescription(),
				'inputModes' => $driver->getSupportedInputModes(),
				'acceptedExtensions' => $driver->getAcceptedExtensions(),
				'optionSchema' => $driver->getOptionSchema(),
			];
		}

		return $out;
	}
}
