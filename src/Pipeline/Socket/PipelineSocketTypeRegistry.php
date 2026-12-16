<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Socket;

use iikiti\CMS\Pipeline\Contract\PipelineSocketTypeProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PipelineSocketTypeRegistry
{
	/** @var array<string, PipelineSocketTypeDescriptor>|null */
	private ?array $types = null;

	/**
	 * @param iterable<PipelineSocketTypeProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.pipeline.socket_type_provider')]
		private readonly iterable $providers = [],
	) {
	}

	public function get(string $key): ?PipelineSocketTypeDescriptor
	{
		$all = $this->all();
		if (isset($all[$key])) {
			return $all[$key];
		}

		// Handle parameterized list types like core.list<core.string>
		if (str_starts_with($key, 'core.list<') && str_ends_with($key, '>')) {
			return $all['core.list'] ?? null;
		}

		return null;
	}

	/** @return array<string, PipelineSocketTypeDescriptor> */
	public function all(): array
	{
		if (null !== $this->types) {
			return $this->types;
		}

		$map = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getSocketTypes() as $descriptor) {
				$map[$descriptor->key] = $descriptor;
			}
		}

		return $this->types = $map;
	}
}
