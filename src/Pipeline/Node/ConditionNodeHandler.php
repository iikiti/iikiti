<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Security\PipelineConditionEvaluator;

final readonly class ConditionNodeHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private PipelineConditionEvaluator $evaluator = new PipelineConditionEvaluator(),
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		return match ($context->nodeKey) {
			'core.condition.if' => $this->handleIf($context),
			'core.condition.switch' => $this->handleSwitch($context),
			'core.condition.gate' => $this->handleGate($context),
			'core.flow.stop' => $this->handleStop($context),
			default => PipelineNodeResult::throwError('unknown_condition_node', sprintf('Unknown condition node "%s".', $context->nodeKey)),
		};
	}

	private function handleIf(PipelineNodeContext $context): PipelineNodeResult
	{
		$rule = is_array($context->config['rule'] ?? null) ? $context->config['rule'] : [];
		$data = is_array($context->inputs['in'] ?? null) ? array_merge($context->inputs['in'], $context->inputs) : $context->inputs;
		$matched = $this->evaluator->evaluate($rule, $data);

		return PipelineNodeResult::continue(
			outputs: ['matched' => $matched, 'payload' => $context->inputs],
			activeBranches: [$matched ? 'true' : 'false'],
		);
	}

	private function handleSwitch(PipelineNodeContext $context): PipelineNodeResult
	{
		$field = is_string($context->config['field'] ?? null) ? $context->config['field'] : 'value';
		$actual = $this->evaluator->resolvePath($context->inputs, $field);
		$cases = is_array($context->config['cases'] ?? null) ? $context->config['cases'] : [];

		foreach ($cases as $caseKey => $expected) {
			if ($actual === $expected) {
				return PipelineNodeResult::continue(
					outputs: ['value' => $actual],
					activeBranches: [(string) $caseKey],
				);
			}
		}

		return PipelineNodeResult::continue(
			outputs: ['value' => $actual],
			activeBranches: ['default'],
		);
	}

	private function handleGate(PipelineNodeContext $context): PipelineNodeResult
	{
		$rule = is_array($context->config['rule'] ?? null) ? $context->config['rule'] : [];
		$data = is_array($context->inputs['in'] ?? null) ? array_merge($context->inputs['in'], $context->inputs) : $context->inputs;
		$passed = $this->evaluator->evaluate($rule, $data);

		if ($passed) {
			return PipelineNodeResult::continue(['out' => $context->inputs['in'] ?? $context->inputs]);
		}

		$onFail = is_string($context->config['onFail'] ?? null) ? $context->config['onFail'] : 'stop_silently';
		if ('throw_error' === $onFail) {
			return PipelineNodeResult::throwError(
				is_string($context->config['errorCode'] ?? null) ? $context->config['errorCode'] : 'gate_failed',
				is_string($context->config['errorMessage'] ?? null) ? $context->config['errorMessage'] : 'Pipeline condition gate failed.',
			);
		}

		return PipelineNodeResult::stopSilently(['reason' => 'gate_stopped_silently']);
	}

	private function handleStop(PipelineNodeContext $context): PipelineNodeResult
	{
		$mode = is_string($context->config['mode'] ?? null) ? $context->config['mode'] : 'silent';
		if ('error' === $mode) {
			return PipelineNodeResult::throwError(
				is_string($context->config['errorCode'] ?? null) ? $context->config['errorCode'] : 'pipeline_stopped_error',
				is_string($context->config['errorMessage'] ?? null) ? $context->config['errorMessage'] : 'Pipeline halted with error.',
			);
		}

		return PipelineNodeResult::stopSilently(['reason' => 'explicit_stop_node']);
	}
}
