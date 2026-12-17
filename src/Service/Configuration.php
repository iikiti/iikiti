<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use iikiti\CMS\Doctrine\Collections\ArrayCollection;
use iikiti\CMS\Service\Configuration as Config;
use Psr\Container\ContainerInterface;

/**
 * Configuration service.
 */
class Configuration implements ContainerInterface
{
	use Config\PluginConfigurationTrait;

	/** @var ArrayCollection<string,mixed> */
	protected ArrayCollection $config;

	/**
	 * @param array<string,mixed> $config
	 */
	public function __construct(array $config)
	{
		$this->config = new ArrayCollection($config);
	}

	public function __clone(): void
	{
		$this->config = new ArrayCollection($this->config->toArray());
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getJson(bool $asObject = false): object|array
	{
		return $asObject ? (object) $this->config->toArray() : $this->config->toArray();
	}

	#[\Override]
	public function get(string $id): mixed
	{
		return $this->config->get($id);
	}

	public function set(string $id, mixed $value): void
	{
		$this->config->set($id, $value);
	}

	#[\Override]
	public function has(string $id): bool
	{
		return $this->config->containsKey($id);
	}
}
