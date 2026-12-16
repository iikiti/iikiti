<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Registry;

use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PipelineTriggerRegistry
{
	/** @var array<string, PipelineTriggerDescriptor>|null */
	private ?array $all = null;

	/**
	 * @param iterable<PipelineTriggerProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.pipeline.trigger_provider')]
		private readonly iterable $providers = [],
		private readonly ?PluginActivationChecker $pluginActivationChecker = null,
	) {
	}

	public function get(string $key, bool $checkActive = false): ?PipelineTriggerDescriptor
	{
		$descriptor = $this->all()[$key] ?? null;
		if (null === $descriptor) {
			return null;
		}
		if ($checkActive && !$this->isPluginActive($descriptor->pluginSlug)) {
			return null;
		}

		return $descriptor;
	}

	/** @return array<string, PipelineTriggerDescriptor> */
	public function all(bool $onlyActive = false): array
	{
		if (null === $this->all) {
			$map = [];
			foreach ($this->providers as $provider) {
				foreach ($provider->getTriggers() as $descriptor) {
					$map[$descriptor->key] = $descriptor;
				}
			}
			$this->all = $map;
		}

		if (!$onlyActive) {
			return $this->all;
		}

		return array_filter(
			$this->all,
			fn (PipelineTriggerDescriptor $d): bool => $this->isPluginActive($d->pluginSlug),
		);
	}

	private function isPluginActive(string $pluginSlug): bool
	{
		if ('core' === $pluginSlug || null === $this->pluginActivationChecker) {
			return true;
		}

		return $this->pluginActivationChecker->isActive($pluginSlug);
	}
}
