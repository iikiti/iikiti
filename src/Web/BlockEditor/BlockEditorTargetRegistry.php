<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class BlockEditorTargetRegistry
{
	/** @var list<BlockEditorTargetProviderInterface> */
	private array $providers = [];

	/**
	 * @param iterable<BlockEditorTargetProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.block_editor_target')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			$this->providers[] = $provider;
		}
	}

	public function get(string $contextType): ?BlockEditorTargetProviderInterface
	{
		foreach ($this->providers as $provider) {
			if ($provider->supports($contextType)) {
				return $provider;
			}
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	public function supportedTypes(): array
	{
		$types = [];
		foreach ($this->providers as $provider) {
			$types[] = $provider->contextType();
		}

		return array_values(array_unique($types));
	}
}
