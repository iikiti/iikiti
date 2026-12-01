<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Outcome of {@see RootWiringUpdater::update()}.
 */
#[Exclude]
final readonly class RootWiringResult
{
	/**
	 * @param list<string> $updatedFiles Relative paths edited (or slated to be edited in dry-run)
	 * @param list<string> $skippedFiles Relative paths where entries were already present
	 * @param list<string> $manualSteps  Human-readable instructions when an edit was skipped or declined
	 */
	public function __construct(
		public array $updatedFiles = [],
		public array $skippedFiles = [],
		public array $manualSteps = [],
	) {
	}
}
