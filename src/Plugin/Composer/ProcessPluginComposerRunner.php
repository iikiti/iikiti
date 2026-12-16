<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Composer;

use Symfony\Component\Process\Process;

final readonly class ProcessPluginComposerRunner implements PluginComposerRunnerInterface
{
	public function __construct(
		private string $composerBinary = 'composer',
		private int $timeoutSeconds = 180,
	) {
	}

	#[\Override]
	public function runUpdate(string $workingDir, string $cacheDir): array
	{
		if (!is_dir($cacheDir)) {
			@mkdir($cacheDir, 0o775, true);
		}

		$process = new Process(
			[
				$this->composerBinary,
				'update',
				'--working-dir='.$workingDir,
				'--no-interaction',
				'--no-scripts',
				'--no-plugins',
				'--no-dev',
				'--prefer-dist',
				'--optimize-autoloader',
			],
			$workingDir,
			[
				'COMPOSER_HOME' => $cacheDir,
				'COMPOSER_ALLOW_SUPERUSER' => '0',
			],
			null,
			(float) $this->timeoutSeconds,
		);
		$process->run();

		return [
			'exitCode' => $process->getExitCode() ?? 1,
			'output' => $process->getOutput(),
			'errorOutput' => $process->getErrorOutput(),
		];
	}
}
