<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Render;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Context-aware save-time structural validator for block editor trees.
 *
 * Unlike {@see BlockTreeValidatorInterface}, implementations receive the
 * target's `contextType`, `contextId`, and `siteId` so they can enforce
 * cross-object constraints (such as site scoping and cycle detection for
 * synced components).
 */
#[AutoconfigureTag('iikiti.cms.context_block_tree_validator')]
interface ContextAwareBlockTreeValidatorInterface
{
	/**
	 * Return the first structural violation in `$tree`, or `null` when valid.
	 *
	 * @param array<string,list<array<string,mixed>>> $tree
	 */
	public function validateForContext(
		array $tree,
		string $contextType,
		int $contextId,
		int $siteId,
	): ?BlockTreeViolation;
}
