<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

final class FlowControlNodeHandler implements PipelineActionHandlerInterface
{
	public const MAX_ITEMS_ASYNC = 500;
	public const MAX_ITEMS_SYNC = 100;

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		return match ($context->nodeKey) {
			'core.flow.split' => $this->handleSplit($context),
			'core.flow.combine' => $this->handleCombine($context),
			'core.merge.join' => PipelineNodeResult::continue(['out' => $context->inputs]),
			default => PipelineNodeResult::throwError('unknown_flow_control_node', sprintf('Unknown flow control node "%s".', $context->nodeKey)),
		};
	}

	private function handleSplit(PipelineNodeContext $context): PipelineNodeResult
	{
		$items = is_array($context->inputs['list'] ?? null) ? array_values($context->inputs['list']) : [];
		$defaultCap = PipelineExecutionMode::ASYNC === $context->executionMode ? self::MAX_ITEMS_ASYNC : self::MAX_ITEMS_SYNC;
		$maxItems = min($defaultCap, max(1, (int) ($context->config['maxItems'] ?? $defaultCap)));

		if (count($items) > $maxItems) {
			return PipelineNodeResult::throwError(
				'split_limit_exceeded',
				sprintf('Splitter input has %d items, exceeding maxItems limit of %d.', count($items), $maxItems),
			);
		}

		return PipelineNodeResult::continue(
			outputs: [
				'items' => $items,
				'total' => count($items),
			],
			metadata: ['split_batch' => true],
		);
	}

	private function handleCombine(PipelineNodeContext $context): PipelineNodeResult
	{
		$mode = is_string($context->config['mode'] ?? null) ? $context->config['mode'] : 'collect_list';
		$items = is_array($context->inputs['items'] ?? null) ? array_values($context->inputs['items']) : array_values($context->inputs);

		return match ($mode) {
			'collect_list' => PipelineNodeResult::continue(['list' => $items, 'count' => count($items)]),
			'merge_object' => PipelineNodeResult::continue(['record' => $this->mergeRecords($items)]),
			'join_string' => PipelineNodeResult::continue([
				'result' => implode(
					(string) ($context->config['delimiter'] ?? ','),
					array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $items),
				),
			]),
			'sum' => PipelineNodeResult::continue([
				'result' => array_sum(array_map(static fn (mixed $v): float => is_numeric($v) ? (float) $v : 0.0, $items)),
			]),
			'count' => PipelineNodeResult::continue(['count' => count($items)]),
			default => PipelineNodeResult::throwError('invalid_combine_mode', sprintf('Unsupported combine mode "%s".', $mode)),
		};
	}

	/**
	 * @param list<mixed> $items
	 *
	 * @return array<string, mixed>
	 */
	private function mergeRecords(array $items): array
	{
		$merged = [];
		foreach ($items as $item) {
			if (is_array($item)) {
				$merged = array_merge($merged, $item);
			}
		}

		return $merged;
	}
}
