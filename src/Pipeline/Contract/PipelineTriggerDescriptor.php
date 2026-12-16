<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

final readonly class PipelineTriggerDescriptor
{
	/**
	 * @param list<PipelineExecutionMode>    $executionModes
	 * @param list<PipelineSocketDefinition> $outputSockets
	 * @param array<string, mixed>           $configSchema
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $pluginSlug = 'core',
		public string $group = 'Core',
		public string $description = '',
		public array $executionModes = [PipelineExecutionMode::ASYNC],
		public array $outputSockets = [],
		public array $configSchema = [],
		public PipelineAccessPolicy $accessPolicy = PipelineAccessPolicy::INTERNAL_ONLY,
		public ?string $requiredPermission = null,
	) {
	}

	public function getOutputSocket(string $name): ?PipelineSocketDefinition
	{
		foreach ($this->outputSockets as $socket) {
			if ($socket->name === $name) {
				return $socket;
			}
		}

		return null;
	}

	public function supportsMode(PipelineExecutionMode $mode): bool
	{
		if (PipelineExecutionMode::HYBRID === $mode) {
			return true;
		}

		return in_array($mode, $this->executionModes, true) ||
			in_array(PipelineExecutionMode::HYBRID, $this->executionModes, true);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'pluginSlug' => $this->pluginSlug,
			'group' => $this->group,
			'description' => $this->description,
			'executionModes' => array_map(static fn (PipelineExecutionMode $m): string => $m->value, $this->executionModes),
			'outputSockets' => array_map(static fn (PipelineSocketDefinition $s): array => $s->toArray(), $this->outputSockets),
			'configSchema' => $this->configSchema,
			'accessPolicy' => $this->accessPolicy->value,
			'requiredPermission' => $this->requiredPermission,
		];
	}
}
