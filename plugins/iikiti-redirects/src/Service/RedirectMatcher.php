<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use iikiti\Extension\Redirects\Dto\CompiledSiteRules;
use iikiti\Extension\Redirects\Dto\RedirectMatchResult;
use iikiti\Extension\Redirects\Entity\RedirectRule;

/**
 * Pure redirect matching engine: Exact -> Prefix (segment-boundary safe) -> Regex
 * (with bounded PCRE limits and post-substitution location validation).
 */
final readonly class RedirectMatcher
{
	private const PCRE_BACKTRACK_LIMIT = '10000';
	private const PCRE_RECURSION_LIMIT = '100';

	public function __construct(
		private RedirectValidator $validator,
	) {
	}

	public function match(
		string $normalizedPath,
		?string $queryString,
		CompiledSiteRules $rules,
		bool $allowExternalTargets = true,
	): ?RedirectMatchResult {
		if ($rules->isEmpty()) {
			return null;
		}

		// 1. Exact match (O(1))
		if (isset($rules->exact[$normalizedPath])) {
			$rule = $rules->exact[$normalizedPath];
			$actionType = $rule['actionType'] ?? RedirectRule::ACTION_REDIRECT;
			if (RedirectRule::ACTION_CONTROLLER === $actionType) {
				return new RedirectMatchResult(
					$rule['id'],
					RedirectRule::MATCH_EXACT,
					200,
					null,
					RedirectRule::ACTION_CONTROLLER,
					$rule['targetRoute'] ?? null,
					$rule['controllerParams'] ?? null,
				);
			}
			if (410 === $rule['status']) {
				return new RedirectMatchResult($rule['id'], RedirectRule::MATCH_EXACT, 410, null);
			}
			$target = (string) $rule['target'];
			if (!$this->validator->isSafeRuntimeLocation($target, $allowExternalTargets)) {
				return null;
			}
			$location = $this->appendQueryString($target, $queryString, $rule['preserveQuery']);

			return new RedirectMatchResult($rule['id'], RedirectRule::MATCH_EXACT, $rule['status'], $location);
		}

		// 2. Prefix match (segment-boundary safe)
		foreach ($rules->prefix as $rule) {
			$source = $rule['source'];
			if ($normalizedPath !== $source && !str_starts_with($normalizedPath, $source.'/')) {
				continue;
			}
			$actionType = $rule['actionType'] ?? RedirectRule::ACTION_REDIRECT;
			if (RedirectRule::ACTION_CONTROLLER === $actionType) {
				return new RedirectMatchResult(
					$rule['id'],
					RedirectRule::MATCH_PREFIX,
					200,
					null,
					RedirectRule::ACTION_CONTROLLER,
					$rule['targetRoute'] ?? null,
					$rule['controllerParams'] ?? null,
				);
			}
			if (410 === $rule['status']) {
				return new RedirectMatchResult($rule['id'], RedirectRule::MATCH_PREFIX, 410, null);
			}
			$suffix = substr($normalizedPath, strlen($source));
			$target = $this->joinPrefixTarget((string) $rule['target'], $suffix);
			if (!$this->validator->isSafeRuntimeLocation($target, $allowExternalTargets)) {
				continue;
			}
			$location = $this->appendQueryString($target, $queryString, $rule['preserveQuery']);

			return new RedirectMatchResult($rule['id'], RedirectRule::MATCH_PREFIX, $rule['status'], $location);
		}

		// 3. Regex match (bounded PCRE limits + post-substitution location check)
		if ([] === $rules->regex) {
			return null;
		}

		$prevBacktrack = ini_get('pcre.backtrack_limit');
		$prevRecursion = ini_get('pcre.recursion_limit');
		@ini_set('pcre.backtrack_limit', self::PCRE_BACKTRACK_LIMIT);
		@ini_set('pcre.recursion_limit', self::PCRE_RECURSION_LIMIT);

		try {
			foreach ($rules->regex as $rule) {
				$delimited = RedirectValidator::compileDelimitedRegex($rule['pattern']);
				$matches = [];
				$matched = @preg_match($delimited, $normalizedPath, $matches);
				if (1 !== $matched) {
					continue;
				}
				$actionType = $rule['actionType'] ?? RedirectRule::ACTION_REDIRECT;
				if (RedirectRule::ACTION_CONTROLLER === $actionType) {
					$interpolatedParams = $this->interpolateControllerParams($rule['controllerParams'] ?? null, $matches);

					return new RedirectMatchResult(
						$rule['id'],
						RedirectRule::MATCH_REGEX,
						200,
						null,
						RedirectRule::ACTION_CONTROLLER,
						$rule['targetRoute'] ?? null,
						$interpolatedParams,
					);
				}
				if (410 === $rule['status']) {
					return new RedirectMatchResult($rule['id'], RedirectRule::MATCH_REGEX, 410, null);
				}

				$expanded = preg_replace_callback(
					'/\$(\d)/',
					static fn (array $m): string => $matches[(int) $m[1]] ?? '',
					(string) $rule['target'],
				);
				if (!is_string($expanded) || !$this->validator->isSafeRuntimeLocation($expanded, $allowExternalTargets)) {
					continue;
				}

				$location = $this->appendQueryString($expanded, $queryString, $rule['preserveQuery']);

				return new RedirectMatchResult($rule['id'], RedirectRule::MATCH_REGEX, $rule['status'], $location);
			}
		} finally {
			if (false !== $prevBacktrack) {
				@ini_set('pcre.backtrack_limit', $prevBacktrack);
			}
			if (false !== $prevRecursion) {
				@ini_set('pcre.recursion_limit', $prevRecursion);
			}
		}

		return null;
	}

	/**
	 * @param array<string, string|int|bool>|null $params
	 * @param array<int|string, string>           $matches
	 *
	 * @return array<string, string|int|bool>|null
	 */
	private function interpolateControllerParams(?array $params, array $matches): ?array
	{
		if (null === $params || [] === $params) {
			return null;
		}
		$resolved = [];
		foreach ($params as $key => $value) {
			if (is_string($value)) {
				$expanded = preg_replace_callback(
					'/\$(\d)/',
					static fn (array $m): string => $matches[(int) $m[1]] ?? '',
					$value,
				);
				$resolved[$key] = is_string($expanded) ? $expanded : $value;
			} else {
				$resolved[$key] = $value;
			}
		}

		return $resolved;
	}

	private function joinPrefixTarget(string $target, string $suffix): string
	{
		if ('' === $suffix) {
			return $target;
		}
		// Split off any query/fragment on the target before appending the path suffix.
		$fragment = '';
		$base = $target;
		if (str_contains($base, '#')) {
			[$base, $frag] = explode('#', $base, 2);
			$fragment = '#'.$frag;
		}
		$query = '';
		if (str_contains($base, '?')) {
			[$base, $q] = explode('?', $base, 2);
			$query = '?'.$q;
		}
		$joinedPath = ('/' === $base ? '' : rtrim($base, '/')).$suffix;

		return $joinedPath.$query.$fragment;
	}

	private function appendQueryString(string $location, ?string $queryString, bool $preserveQueryString): string
	{
		if (!$preserveQueryString || null === $queryString || '' === $queryString) {
			return $location;
		}
		$fragment = '';
		$base = $location;
		if (str_contains($base, '#')) {
			[$base, $frag] = explode('#', $base, 2);
			$fragment = '#'.$frag;
		}
		$separator = str_contains($base, '?') ? '&' : '?';

		return $base.$separator.$queryString.$fragment;
	}
}
