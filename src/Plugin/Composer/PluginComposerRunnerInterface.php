<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Composer;

interface PluginComposerRunnerInterface
{
	/**
	 * Runs `composer update` inside the isolated plugin extensions directory.
	 *
	 * @return array{exitCode: int, output: string, errorOutput: string}
	 */
	public function runUpdate(string $workingDir, string $cacheDir): array;
}
