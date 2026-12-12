<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

/**
 * Result of a batched dynamic variable resolution pass for a single provider.
 */
final readonly class DynamicVariableResolutionResult
{
	/**
	 * @param array<string, string> $values     Resolved values keyed by token body (`namespace.key` or `namespace.key|format`)
	 * @param array<string, true>   $htmlTokens Token bodies whose resolved string is intentionally safe HTML (e.g. `tel:`/`mailto:`/Microdata)
	 * @param list<string>          $cacheTags  Fragment/response cache tags to invalidate when underlying data changes
	 */
	public function __construct(
		public array $values = [],
		public array $htmlTokens = [],
		public array $cacheTags = [],
	) {
	}
}
