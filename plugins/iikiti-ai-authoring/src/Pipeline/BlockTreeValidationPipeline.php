<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Pipeline;

use iikiti\CMS\Web\BlockEditor\Render\BlockTreeValidatorInterface;
use iikiti\CMS\Web\BlockEditor\Render\ContextAwareBlockTreeValidatorInterface;
use iikiti\CMS\Web\BlockEditor\Render\RootContainerRule;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\Extension\AiAuthoring\Exception\AiLayoutValidationException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Runs iikiti's full server-side block tree validation and rich-text
 * sanitization stack on candidate AI-generated trees.
 */
final class BlockTreeValidationPipeline
{
	/** @var list<BlockTreeValidatorInterface> */
	private readonly array $treeValidators;

	/** @var list<ContextAwareBlockTreeValidatorInterface> */
	private readonly array $contextValidators;

	/**
	 * @param iterable<BlockTreeValidatorInterface>             $treeValidators
	 * @param iterable<ContextAwareBlockTreeValidatorInterface> $contextValidators
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.block_tree_validator')]
		iterable $treeValidators = [],
		#[AutowireIterator('iikiti.cms.context_block_tree_validator')]
		iterable $contextValidators = [],
		private readonly ?BlockTreeSanitizer $treeSanitizer = null,
	) {
		$tv = [];
		foreach ($treeValidators as $v) {
			$tv[] = $v;
		}
		$this->treeValidators = $tv;

		$cv = [];
		foreach ($contextValidators as $v) {
			$cv[] = $v;
		}
		$this->contextValidators = $cv;
	}

	/**
	 * Validates and sanitizes `$tree`, returning the sanitized tree or throwing
	 * {@see AiLayoutValidationException} on any structural or context violation.
	 *
	 * @param array<string,list<array<string,mixed>>> $tree
	 *
	 * @return array<string,list<array<string,mixed>>>
	 */
	public function validateAndSanitize(array $tree, string $contextType, int $contextId, int $siteId): array
	{
		$rootViolations = RootContainerRule::violations($tree);
		if ([] !== $rootViolations) {
			throw new AiLayoutValidationException(
				'Only container blocks may be placed at the root of a region.',
				$rootViolations,
			);
		}

		foreach ($this->treeValidators as $validator) {
			$violation = $validator->validate($tree);
			if (null !== $violation) {
				throw new AiLayoutValidationException($violation->message, [$violation->toArray()]);
			}
		}

		foreach ($this->contextValidators as $validator) {
			$violation = $validator->validateForContext($tree, $contextType, $contextId, $siteId);
			if (null !== $violation) {
				throw new AiLayoutValidationException($violation->message, [$violation->toArray()]);
			}
		}

		if (null !== $this->treeSanitizer) {
			/** @var array<string,list<array<string,mixed>>> $sanitized */
			$sanitized = $this->treeSanitizer->sanitizeTree($tree);

			return $sanitized;
		}

		return $tree;
	}
}
