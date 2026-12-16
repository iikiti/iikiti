<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

final class NumberUtilNodeHandler implements PipelineActionHandlerInterface
{
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$op = is_string($context->config['operation'] ?? null) ? $context->config['operation'] : 'add';
		$a = is_numeric($context->inputs['a'] ?? $context->config['a'] ?? null) ? (float) ($context->inputs['a'] ?? $context->config['a']) : 0.0;
		$b = is_numeric($context->inputs['b'] ?? $context->config['b'] ?? null) ? (float) ($context->inputs['b'] ?? $context->config['b']) : 0.0;

		return match ($op) {
			'add' => PipelineNodeResult::continue(['result' => $a + $b]),
			'subtract' => PipelineNodeResult::continue(['result' => $a - $b]),
			'multiply' => PipelineNodeResult::continue(['result' => $a * $b]),
			'divide' => 0.0 === $b ?
				PipelineNodeResult::throwError('division_by_zero', 'Cannot divide by zero.') :
				PipelineNodeResult::continue(['result' => $a / $b]),
			'modulo' => 0.0 === $b ?
				PipelineNodeResult::throwError('division_by_zero', 'Cannot compute modulo by zero.') :
				PipelineNodeResult::continue(['result' => fmod($a, $b)]),
			'round' => PipelineNodeResult::continue(['result' => round($a, (int) ($context->config['precision'] ?? 0))]),
			'floor' => PipelineNodeResult::continue(['result' => floor($a)]),
			'ceil' => PipelineNodeResult::continue(['result' => ceil($a)]),
			'abs' => PipelineNodeResult::continue(['result' => abs($a)]),
			'min' => PipelineNodeResult::continue(['result' => min($a, $b)]),
			'max' => PipelineNodeResult::continue(['result' => max($a, $b)]),
			'clamp' => PipelineNodeResult::continue([
				'result' => max(
					(float) ($context->config['min'] ?? 0.0),
					min((float) ($context->config['max'] ?? 100.0), $a),
				),
			]),
			'format_number' => PipelineNodeResult::continue([
				'formatted' => number_format($a, (int) ($context->config['decimals'] ?? 2)),
			]),
			'format_currency' => PipelineNodeResult::continue([
				'formatted' => sprintf(
					'%s%s',
					(string) ($context->config['symbol'] ?? '$'),
					number_format($a, (int) ($context->config['decimals'] ?? 2)),
				),
			]),
			default => PipelineNodeResult::throwError('invalid_number_operation', sprintf('Unsupported number operation "%s".', $op)),
		};
	}
}
