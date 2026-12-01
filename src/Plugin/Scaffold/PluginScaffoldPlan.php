<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Plugin\PluginManifest;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Immutable output of {@see PluginScaffoldPlanner::plan()}.
 */
#[Exclude]
final readonly class PluginScaffoldPlan
{
	/**
	 * @param list<string>       $effectiveWith
	 * @param list<string>       $impliedStubs
	 * @param list<ScaffoldFile> $files
	 */
	public function __construct(
		public PluginScaffoldRequest $request,
		public PluginManifest $manifest,
		public string $pluginRelativeDir,
		public ?string $testsRelativeDir,
		public array $effectiveWith,
		public array $impliedStubs,
		public array $files,
	) {
	}
}
