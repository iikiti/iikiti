<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

final class StringUtilNodeHandler implements PipelineActionHandlerInterface
{
	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$op = is_string($context->config['operation'] ?? null) ? $context->config['operation'] : 'trim';
		$input = $context->inputs['value'] ?? $context->config['value'] ?? '';
		$str = is_scalar($input) ? (string) $input : '';

		return match ($op) {
			'trim' => PipelineNodeResult::continue(['result' => trim($str)]),
			'lower' => PipelineNodeResult::continue(['result' => mb_strtolower($str)]),
			'upper' => PipelineNodeResult::continue(['result' => mb_strtoupper($str)]),
			'slugify' => PipelineNodeResult::continue(['result' => trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($str)), '-')]),
			'concat' => PipelineNodeResult::continue(['result' => $str . (is_scalar($context->inputs['append'] ?? $context->config['append'] ?? '') ? (string) ($context->inputs['append'] ?? $context->config['append'] ?? '') : '')]),
			'truncate' => PipelineNodeResult::continue(['result' => mb_substr($str, 0, max(0, (int) ($context->config['length'] ?? 100)))]),
			'replace' => PipelineNodeResult::continue([
				'result' => str_replace(
					(string) ($context->config['search'] ?? ''),
					(string) ($context->config['replace'] ?? ''),
					$str,
				),
			]),
			'split' => PipelineNodeResult::continue([
				'list' => '' === (string) ($context->config['delimiter'] ?? ',')
					? [$str]
					: explode((string) ($context->config['delimiter'] ?? ','), $str),
			]),
			'join' => PipelineNodeResult::continue([
				'result' => is_array($context->inputs['list'] ?? null)
					? implode((string) ($context->config['delimiter'] ?? ','), array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $context->inputs['list']))
					: $str,
			]),
			'url_encode' => PipelineNodeResult::continue(['result' => rawurlencode($str)]),
			'base64_encode' => PipelineNodeResult::continue(['result' => base64_encode($str)]),
			'base64_decode' => false === ($decoded = base64_decode($str, true))
				? PipelineNodeResult::throwError('invalid_base64', 'Input is not valid base64.')
				: PipelineNodeResult::continue(['result' => $decoded]),
			'template' => PipelineNodeResult::continue(['result' => $this->renderTemplate((string) ($context->config['template'] ?? $str), $context->inputs)]),
			'regex_extract' => $this->regexExtract($str, (string) ($context->config['pattern'] ?? '')),
			default => PipelineNodeResult::throwError('invalid_string_operation', sprintf('Unsupported string operation "%s".', $op)),
		};
	}

	/** @param array<string, mixed> $inputs */
	private function renderTemplate(string $template, array $inputs): string
	{
		return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', static function (array $m) use ($inputs): string {
			$val = $inputs[$m[1]] ?? '';

			return is_scalar($val) ? (string) $val : '';
		}, $template);
	}

	private function regexExtract(string $subject, string $pattern): PipelineNodeResult
	{
		if ('' === $pattern || strlen($pattern) > 256) {
			return PipelineNodeResult::throwError('invalid_regex', 'Regex pattern must be 1–256 characters.');
		}
		$delimited = '/' . str_replace('/', '\/', $pattern) . '/u';
		$prev = ini_get('pcre.backtrack_limit');
		ini_set('pcre.backtrack_limit', '10000');
		try {
			$matches = [];
			$ok = @preg_match($delimited, $subject, $matches);
			if (false === $ok) {
				return PipelineNodeResult::throwError('regex_error', 'Regex execution failed or exceeded backtrack limit.');
			}

			return PipelineNodeResult::continue([
				'result' => $matches[1] ?? $matches[0] ?? '',
				'matched' => 1 === $ok,
			]);
		} finally {
			if (false !== $prev) {
				ini_set('pcre.backtrack_limit', $prev);
			}
		}
	}
}
