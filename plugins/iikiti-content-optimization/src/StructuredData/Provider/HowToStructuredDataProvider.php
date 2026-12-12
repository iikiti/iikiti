<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class HowToStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'how_to';
	}

	public function label(): string
	{
		return 'How-To Guide';
	}

	public function description(): string
	{
		return 'Step-by-step HowTo instructions with optional supplies, tools, and duration.';
	}

	public function schemaTypes(): array
	{
		return ['HowTo'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$rawSteps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
		$steps = [];
		foreach ($rawSteps as $step) {
			if (!is_array($step)) {
				continue;
			}
			$text = $this->str($step, 'text');
			if ('' === $text) {
				continue;
			}
			$entry = ['@type' => 'HowToStep', 'text' => $text];
			$stepName = $this->str($step, 'name');
			if ('' !== $stepName) {
				$entry['name'] = $stepName;
			}
			$stepUrl = $this->resolveUrl($this->str($step, 'url'), $context);
			if ('' !== $stepUrl) {
				$entry['url'] = $stepUrl;
			}
			$steps[] = $entry;
		}

		if ([] === $steps) {
			return [];
		}

		$node = [
			'@type' => 'HowTo',
			'@id' => $context->canonicalUrl.'#howto',
			'name' => $this->str($data, 'name', $context->pageTitle),
			'step' => $steps,
		];
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		$totalTime = $this->str($data, 'totalTime');
		if ('' !== $totalTime) {
			$node['totalTime'] = $totalTime;
		}
		$supplies = $this->strList($data, 'supplies');
		if ([] !== $supplies) {
			$node['supply'] = array_map(static fn (string $s): array => ['@type' => 'HowToSupply', 'name' => $s], $supplies);
		}
		$tools = $this->strList($data, 'tools');
		if ([] !== $tools) {
			$node['tool'] = array_map(static fn (string $t): array => ['@type' => 'HowToTool', 'name' => $t], $tools);
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}

		return [$node];
	}
}
