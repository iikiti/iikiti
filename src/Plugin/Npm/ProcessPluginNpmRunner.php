<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Npm;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final readonly class ProcessPluginNpmRunner implements PluginNpmRunnerInterface
{
	public function __construct(
		private ?string $bunBinary = null,
		private ?string $npmBinary = null,
		private int $timeoutSeconds = 180,
	) {
	}

	#[\Override]
	public function runInstall(string $workingDir, string $cacheDir): array
	{
		if (!is_dir($cacheDir)) {
			@mkdir($cacheDir, 0o775, true);
		}

		$finder = new ExecutableFinder();
		$bun = $this->bunBinary ?? $finder->find('bun');
		if (is_string($bun) && '' !== $bun) {
			$cmd = [$bun, 'install', '--cwd', $workingDir, '--ignore-scripts', '--no-progress', '--registry=https://registry.npmjs.org/'];
			$env = [
				'BUN_INSTALL_CACHE_DIR' => $cacheDir.'/bun',
				'BUN_CONFIG_REGISTRY' => 'https://registry.npmjs.org/',
				'NPM_CONFIG_REGISTRY' => 'https://registry.npmjs.org/',
				'NODE_OPTIONS' => '',
			];
		} else {
			$npm = $this->npmBinary ?? ($finder->find('npm') ?? 'npm');
			$cmd = [$npm, 'install', '--prefix', $workingDir, '--ignore-scripts', '--no-audit', '--no-fund', '--omit=dev', '--registry=https://registry.npmjs.org/'];
			$env = [
				'npm_config_cache' => $cacheDir.'/npm',
				'NPM_CONFIG_REGISTRY' => 'https://registry.npmjs.org/',
				'BUN_CONFIG_REGISTRY' => 'https://registry.npmjs.org/',
				'NODE_OPTIONS' => '',
			];
		}

		$process = new Process($cmd, $workingDir, $env, null, (float) $this->timeoutSeconds);
		$process->run();

		return [
			'exitCode' => $process->getExitCode() ?? 1,
			'output' => $process->getOutput(),
			'errorOutput' => $process->getErrorOutput(),
		];
	}
}
