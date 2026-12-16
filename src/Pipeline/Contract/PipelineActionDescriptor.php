<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;

final readonly class PipelineActionDescriptor
{
	/**
	 * @param list<PipelineExecutionMode>    $executionModes
	 * @param list<PipelineSocketDefinition> $inputSockets
	 * @param list<PipelineSocketDefinition> $outputSockets
	 * @param array<string, mixed>           $configSchema
	 * @param list<string>                   $secretReferenceFields     Config field names that must store credential IDs, never plaintext secrets
	 * @param list<string>                   $requiredConsentCategories
	 */
	public function __construct(
		public string $key,
		public string $label,
		public PipelineNodeKind $kind = PipelineNodeKind::ACTION,
		public string $pluginSlug = 'core',
		public string $group = 'Core',
		public string $description = '',
		public array $executionModes = [PipelineExecutionMode::ASYNC, PipelineExecutionMode::INTERACTIVE],
		public array $inputSockets = [],
		public array $outputSockets = [],
		public array $configSchema = [],
		public bool $isInteractiveStep = false,
		public bool $isOutboundChannel = false,
		public ?string $outboundChannelType = null,
		public array $secretReferenceFields = [],
		public array $requiredConsentCategories = [],
	) {
	}

	public function getInputSocket(string $name): ?PipelineSocketDefinition
	{
		foreach ($this->inputSockets as $socket) {
			if ($socket->name === $name) {
				return $socket;
			}
		}

		return null;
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
			'kind' => $this->kind->value,
			'pluginSlug' => $this->pluginSlug,
			'group' => $this->group,
			'description' => $this->description,
			'executionModes' => array_map(static fn (PipelineExecutionMode $m): string => $m->value, $this->executionModes),
			'inputSockets' => array_map(static fn (PipelineSocketDefinition $s): array => $s->toArray(), $this->inputSockets),
			'outputSockets' => array_map(static fn (PipelineSocketDefinition $s): array => $s->toArray(), $this->outputSockets),
			'configSchema' => $this->configSchema,
			'isInteractiveStep' => $this->isInteractiveStep,
			'isOutboundChannel' => $this->isOutboundChannel,
			'secretReferenceFields' => $this->secretReferenceFields,
			'requiredConsentCategories' => $this->requiredConsentCategories,
		];
	}
}
