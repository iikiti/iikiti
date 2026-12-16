<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Registry;

use iikiti\CMS\Pipeline\Contract\PipelineGraphValidatorInterface;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineValidationError;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PipelineGraphValidatorRegistry
{
	/**
	 * @param iterable<PipelineGraphValidatorInterface> $validators
	 */
	public function __construct(
		#[AutowireIterator('iikiti.pipeline.graph_validator')]
		private readonly iterable $validators = [],
	) {
	}

	/**
	 * @return list<PipelineValidationError>
	 */
	public function validate(PipelineGraph $graph, PipelineExecutionMode $mode, ?string $policyKey = null): array
	{
		$errors = [];
		foreach ($this->validators as $validator) {
			if (!$validator->supports($policyKey, $mode)) {
				continue;
			}
			foreach ($validator->validate($graph, $mode, $policyKey) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
	}
}
