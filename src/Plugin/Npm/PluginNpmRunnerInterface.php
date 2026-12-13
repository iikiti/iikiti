<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Npm;

interface PluginNpmRunnerInterface
{
	/**
	 * Runs `bun install` (preferred) or `npm install` inside the isolated plugin extensions directory.
	 *
	 * @return array{exitCode: int, output: string, errorOutput: string}
	 */
	public function runInstall(string $workingDir, string $cacheDir): array;
}
