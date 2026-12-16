<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Security\PipelineConditionEvaluator;

final readonly class ArrayUtilNodeHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private PipelineConditionEvaluator $conditionEvaluator = new PipelineConditionEvaluator(),
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$op = is_string($context->config['operation'] ?? null) ? $context->config['operation'] : 'length';
		$list = is_array($context->inputs['list'] ?? null) ? array_values($context->inputs['list']) : [];

		return match ($op) {
			'length' => PipelineNodeResult::continue(['count' => count($list)]),
			'first' => PipelineNodeResult::continue(['item' => $list[0] ?? null]),
			'last' => PipelineNodeResult::continue(['item' => [] !== $list ? $list[array_key_last($list)] : null]),
			'unique' => PipelineNodeResult::continue(['list' => array_values(array_unique($list, \SORT_REGULAR))]),
			'slice' => PipelineNodeResult::continue([
				'list' => array_slice(
					$list,
					(int) ($context->config['offset'] ?? 0),
					isset($context->config['length']) ? (int) $context->config['length'] : null,
				),
			]),
			'concat' => PipelineNodeResult::continue([
				'list' => array_merge($list, is_array($context->inputs['other'] ?? null) ? array_values($context->inputs['other']) : []),
			]),
			'flatten' => PipelineNodeResult::continue(['list' => $this->flatten($list)]),
			'pluck', 'map_field' => PipelineNodeResult::continue([
				'list' => array_map(
					fn (mixed $item): mixed => is_array($item) ? $this->conditionEvaluator->resolvePath($item, (string) ($context->config['field'] ?? '')) : null,
					$list,
				),
			]),
			'includes' => PipelineNodeResult::continue([
				'matched' => in_array($context->inputs['needle'] ?? $context->config['needle'] ?? null, $list, true),
			]),
			'sort' => PipelineNodeResult::continue(['list' => $this->sortList($list, (string) ($context->config['direction'] ?? 'asc'))]),
			'filter' => PipelineNodeResult::continue([
				'list' => array_values(array_filter(
					$list,
					fn (mixed $item): bool => is_array($context->config['rule'] ?? null) &&
						$this->conditionEvaluator->evaluate($context->config['rule'], is_array($item) ? $item : ['value' => $item]),
				)),
			]),
			'find' => PipelineNodeResult::continue(['item' => $this->findFirst($list, is_array($context->config['rule'] ?? null) ? $context->config['rule'] : [])]),
			default => PipelineNodeResult::throwError('invalid_array_operation', sprintf('Unsupported array operation "%s".', $op)),
		};
	}

	/**
	 * @param list<mixed> $list
	 *
	 * @return list<mixed>
	 */
	private function flatten(array $list): array
	{
		$out = [];
		foreach ($list as $item) {
			if (is_array($item)) {
				foreach ($item as $sub) {
					$out[] = $sub;
				}
			} else {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * @param list<mixed> $list
	 *
	 * @return list<mixed>
	 */
	private function sortList(array $list, string $direction): array
	{
		usort($list, static function (mixed $a, mixed $b) use ($direction): int {
			$cmp = $a <=> $b;

			return 'desc' === strtolower($direction) ? -$cmp : $cmp;
		});

		return $list;
	}

	/**
	 * @param list<mixed>          $list
	 * @param array<string, mixed> $rule
	 */
	private function findFirst(array $list, array $rule): mixed
	{
		foreach ($list as $item) {
			if ($this->conditionEvaluator->evaluate($rule, is_array($item) ? $item : ['value' => $item])) {
				return $item;
			}
		}

		return null;
	}
}
