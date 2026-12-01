<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Represents a single rendered file slated to be written into either the
 * plugin package tree or (for bundled plugins) the host `tests/Plugin/` tree.
 */
#[Exclude]
final readonly class ScaffoldFile
{
	public const string TREE_PLUGIN = 'plugin';
	public const string TREE_TESTS = 'tests';

	public function __construct(
		public string $relativePath,
		public string $contents,
		public string $tree = self::TREE_PLUGIN,
	) {
		if ('' === $relativePath || str_starts_with($relativePath, '/') || str_starts_with($relativePath, '\\')) {
			throw new \InvalidArgumentException(sprintf('Scaffold file path "%s" must be a non-empty relative path.', $relativePath));
		}

		if (self::TREE_PLUGIN !== $tree && self::TREE_TESTS !== $tree) {
			throw new \InvalidArgumentException(sprintf('Invalid scaffold tree "%s". Expected "%s" or "%s".', $tree, self::TREE_PLUGIN, self::TREE_TESTS));
		}
	}
}
