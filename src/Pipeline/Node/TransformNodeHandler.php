<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Security\PipelineConditionEvaluator;
use iikiti\CMS\Pipeline\Security\PipelinePayloadRedactor;

final readonly class TransformNodeHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private PipelineConditionEvaluator $evaluator = new PipelineConditionEvaluator(),
		private PipelinePayloadRedactor $redactor = new PipelinePayloadRedactor(),
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		return match ($context->nodeKey) {
			'core.transform.map_fields' => $this->mapFields($context),
			'core.transform.redact' => PipelineNodeResult::continue(['record' => $this->redactor->redact($context->inputs)]),
			'core.transform.json_parse' => $this->jsonParse($context),
			'core.transform.json_stringify' => PipelineNodeResult::continue([
				'result' => json_encode($context->inputs['value'] ?? $context->inputs, \JSON_THROW_ON_ERROR),
			]),
			default => PipelineNodeResult::throwError('unknown_transform_node', sprintf('Unknown transform node "%s".', $context->nodeKey)),
		};
	}

	private function mapFields(PipelineNodeContext $context): PipelineNodeResult
	{
		$mapping = is_array($context->config['mapping'] ?? null) ? $context->config['mapping'] : [];
		$source = is_array($context->inputs['record'] ?? null) ? $context->inputs['record'] : $context->inputs;
		$mapped = [];

		foreach ($mapping as $targetKey => $sourcePath) {
			if (is_string($sourcePath)) {
				$mapped[(string) $targetKey] = $this->evaluator->resolvePath($source, $sourcePath);
			}
		}

		return PipelineNodeResult::continue(['record' => $mapped]);
	}

	private function jsonParse(PipelineNodeContext $context): PipelineNodeResult
	{
		$raw = $context->inputs['value'] ?? '';
		if (!is_string($raw)) {
			return PipelineNodeResult::throwError('invalid_json', 'Input must be a JSON string.');
		}
		try {
			$decoded = json_decode($raw, true, 32, \JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			return PipelineNodeResult::throwError('invalid_json', $e->getMessage());
		}

		return PipelineNodeResult::continue(['json' => $decoded]);
	}
}
