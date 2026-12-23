<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Pipeline;

use iikiti\CMS\Geo\EuCountryList;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

/**
 * Evaluates a coarse ISO-2 country code against an allowed CSV country list
 * and/or EU membership flag inside Visual Pipelines.
 */
final class CheckCountryActionHandler implements PipelineActionHandlerInterface
{
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$rawCountry = $context->inputs['country'] ?? '';
		$country = is_string($rawCountry) ? strtoupper(trim($rawCountry)) : '';
		if (1 !== preg_match('/^[A-Z]{2}$/D', $country)) {
			return PipelineNodeResult::continue(['matched' => false]);
		}

		$isEuOnly = (bool) ($context->inputs['isEuOnly'] ?? false);
		if ($isEuOnly && !EuCountryList::isEu($country)) {
			return PipelineNodeResult::continue(['matched' => false]);
		}

		$rawCountries = $context->inputs['countries'] ?? '';
		$allowed = [];
		if (is_string($rawCountries) && '' !== trim($rawCountries)) {
			foreach (explode(',', $rawCountries) as $entry) {
				$code = strtoupper(trim($entry));
				if (1 === preg_match('/^[A-Z]{2}$/D', $code)) {
					$allowed[] = $code;
				}
			}
		}

		if ([] !== $allowed && !in_array($country, $allowed, true)) {
			return PipelineNodeResult::continue(['matched' => false]);
		}

		return PipelineNodeResult::continue(['matched' => true]);
	}
}
