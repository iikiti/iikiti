<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use iikiti\CMS\Event\Listener\DynamicDiscriminatorMapListener;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Rebuilds the compiled Symfony container after plugin files change.
 *
 * Enabling, disabling, installing or removing a plugin changes which bundles
 * are registered, so the container must be recompiled. Rebuilds are scheduled
 * and flushed once at the end of a batch so multi-site operations do not trigger
 * one rebuild per site.
 */
class PluginContainerRebuilder
{
	private bool $scheduled = false;

	private bool $lastRebuildSuccessful = true;

	private ?string $lastError = null;

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment,
		#[Autowire('%iikiti.plugin.auto_rebuild%')]
		private readonly bool $enabled = true,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?DynamicDiscriminatorMapListener $discriminatorListener = null,
	) {
	}

	public function schedule(): void
	{
		$this->scheduled = true;
		$this->invalidateBootCaches();
	}

	/**
	 * Run a single cache rebuild if one has been scheduled.
	 */
	public function flush(): bool
	{
		if (!$this->scheduled) {
			return true;
		}

		$this->scheduled = false;

		return $this->rebuild();
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	/**
	 * Whether the most recent rebuild (if any) completed successfully.
	 */
	public function wasLastRebuildSuccessful(): bool
	{
		return $this->lastRebuildSuccessful;
	}

	public function getLastError(): ?string
	{
		return $this->lastError;
	}

	public function rebuild(): bool
	{
		$this->lastRebuildSuccessful = true;
		$this->lastError = null;
		$this->invalidateBootCaches();

		if (!$this->enabled) {
			return false;
		}

		$console = $this->projectDir.'/bin/console';
		if (!is_file($console)) {
			$this->lastRebuildSuccessful = false;
			$this->lastError = sprintf('Console binary not found at "%s".', $console);

			return false;
		}

		$process = new Process([PHP_BINARY, $console, 'cache:clear', '--no-interaction', '--env='.$this->environment]);
		$process->setTimeout(300);
		$process->run();

		if (!$process->isSuccessful()) {
			$this->lastRebuildSuccessful = false;
			$errOut = $process->getErrorOutput();
			$rawError = trim('' !== $errOut ? $errOut : $process->getOutput());
			$this->lastError = '' !== $rawError ? substr($rawError, 0, 2000) : 'Container cache:clear exited with a non-zero status.';
			$this->logger?->error('Plugin container rebuild failed.', [
				'output' => $this->lastError,
			]);

			return false;
		}

		return true;
	}

	private function invalidateBootCaches(): void
	{
		$baseCacheDir = $this->projectDir.'/var/cache/'.$this->environment;
		foreach ([$baseCacheDir.'/iikiti_plugin_boot.php', $baseCacheDir.'/consumer/iikiti_plugin_boot.php'] as $path) {
			if (is_file($path)) {
				@unlink($path);
			}
			if (function_exists('opcache_invalidate')) {
				@opcache_invalidate($path, true);
			}
		}
		$this->discriminatorListener?->invalidateRetainedDiscriminatorCache();
	}
}
