<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Registry;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PipelineActionRegistry
{
	/** @var array<string, PipelineActionDescriptor>|null */
	private ?array $descriptors = null;

	/** @var array<string, PipelineActionProviderInterface>|null */
	private ?array $providerByKey = null;

	/**
	 * @param iterable<PipelineActionProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.pipeline.action_provider')]
		private readonly iterable $providers = [],
		private readonly ?PluginActivationChecker $pluginActivationChecker = null,
	) {
	}

	public function get(string $key, bool $checkActive = false): ?PipelineActionDescriptor
	{
		$this->boot();
		$descriptor = $this->descriptors[$key] ?? null;
		if (null === $descriptor) {
			return null;
		}
		if ($checkActive && !$this->isPluginActive($descriptor->pluginSlug)) {
			return null;
		}

		return $descriptor;
	}

	public function getHandler(string $key): ?PipelineActionHandlerInterface
	{
		$this->boot();
		$descriptor = $this->descriptors[$key] ?? null;
		if (null === $descriptor || !$this->isPluginActive($descriptor->pluginSlug)) {
			return null;
		}
		$provider = $this->providerByKey[$key] ?? null;

		return $provider?->getHandler($key);
	}

	/** @return array<string, PipelineActionDescriptor> */
	public function all(bool $onlyActive = false): array
	{
		$this->boot();
		$descriptors = $this->descriptors ?? [];

		if (!$onlyActive) {
			return $descriptors;
		}

		return array_filter(
			$descriptors,
			fn (PipelineActionDescriptor $d): bool => $this->isPluginActive($d->pluginSlug),
		);
	}

	private function boot(): void
	{
		if (null !== $this->descriptors) {
			return;
		}

		$descriptors = [];
		$providerByKey = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getActions() as $descriptor) {
				$descriptors[$descriptor->key] = $descriptor;
				$providerByKey[$descriptor->key] = $provider;
			}
		}

		$this->descriptors = $descriptors;
		$this->providerByKey = $providerByKey;
	}

	private function isPluginActive(string $pluginSlug): bool
	{
		if ('core' === $pluginSlug || null === $this->pluginActivationChecker) {
			return true;
		}

		return $this->pluginActivationChecker->isActive($pluginSlug);
	}
}
