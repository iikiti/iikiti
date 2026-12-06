<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\PluginLoader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Safely materializes a {@see PluginScaffoldPlan} onto disk using a staging
 * directory under `var/scaffold/` and atomic per-tree `rename()`.
 *
 * Enforces strict path containment, refuses symlinks along target paths, never
 * overwrites existing targets, and rolls back the first tree if the second tree
 * rename fails.
 */
#[When('dev')]
#[When('test')]
final class ScaffoldWriter
{
	private const array ALLOWED_PLUGIN_ROOTS = [
		PluginLoader::BUILTIN_DIR,
		PluginLoader::INSTALLED_DIR,
	];

	private const string ALLOWED_TESTS_ROOT = 'tests/Plugin';

	/**
	 * @param (\Closure(string, string): bool)|null $renamer Optional rename seam for deterministic rollback tests
	 */
	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		private readonly ?\Closure $renamer = null,
	) {
	}

	/**
	 * Write all files in the plan (or validate and return planned paths on `--dry-run`).
	 *
	 * @return list<string> Relative paths from the project root
	 *
	 * @throws PluginException
	 */
	public function write(PluginScaffoldPlan $plan): array
	{
		$realProjectDir = realpath($this->projectDir);
		if (false === $realProjectDir) {
			throw new PluginException(sprintf('Project root "%s" does not exist.', $this->projectDir));
		}

		$this->assertAllowedTreeRoot($plan->pluginRelativeDir, self::ALLOWED_PLUGIN_ROOTS);
		$pluginTargetPath = $this->resolveAndValidateTargetPath($realProjectDir, $plan->pluginRelativeDir);

		$testsFiles = array_values(array_filter(
			$plan->files,
			static fn (ScaffoldFile $file): bool => ScaffoldFile::TREE_TESTS === $file->tree,
		));
		$pluginFiles = array_values(array_filter(
			$plan->files,
			static fn (ScaffoldFile $file): bool => ScaffoldFile::TREE_PLUGIN === $file->tree,
		));

		$testsTargetPath = null;
		if ([] !== $testsFiles) {
			if (null === $plan->testsRelativeDir) {
				throw new PluginException('Plan contains test-tree files but no testsRelativeDir was configured.');
			}
			$this->assertAllowedTreeRoot($plan->testsRelativeDir, [self::ALLOWED_TESTS_ROOT]);
			$testsTargetPath = $this->resolveAndValidateTargetPath($realProjectDir, $plan->testsRelativeDir);
		}

		$plannedRelativePaths = [];
		foreach ($pluginFiles as $file) {
			$this->assertSafeRelativeFilePath($file->relativePath);
			$plannedRelativePaths[] = $plan->pluginRelativeDir.'/'.$file->relativePath;
		}
		if (null !== $plan->testsRelativeDir) {
			foreach ($testsFiles as $file) {
				$this->assertSafeRelativeFilePath($file->relativePath);
				$plannedRelativePaths[] = $plan->testsRelativeDir.'/'.$file->relativePath;
			}
		}

		if ($plan->request->dryRun) {
			return $plannedRelativePaths;
		}

		$this->assertSafeStagingBase($realProjectDir);

		$runId = bin2hex(random_bytes(8));
		$stagingRoot = $realProjectDir.'/var/scaffold/'.$runId;
		$stagingPluginDir = $stagingRoot.'/plugin';
		$stagingTestsDir = $stagingRoot.'/tests';

		$pluginMoved = false;
		try {
			$this->ensureDirectory($stagingPluginDir);
			foreach ($pluginFiles as $file) {
				$this->writeStagedFile($stagingPluginDir, $file->relativePath, $file->contents);
			}

			if (null !== $testsTargetPath) {
				$this->ensureDirectory($stagingTestsDir);
				foreach ($testsFiles as $file) {
					$this->writeStagedFile($stagingTestsDir, $file->relativePath, $file->contents);
				}
			}

			$this->ensureDirectory(dirname($pluginTargetPath));
			if (!$this->atomicRename($stagingPluginDir, $pluginTargetPath)) {
				throw new PluginException(sprintf('Failed to move staged plugin directory into "%s".', $plan->pluginRelativeDir));
			}
			$pluginMoved = true;

			if (null !== $testsTargetPath) {
				$this->ensureDirectory(dirname($testsTargetPath));
				if (!$this->atomicRename($stagingTestsDir, $testsTargetPath)) {
					$this->removeDirectory($pluginTargetPath);
					$pluginMoved = false;

					throw new PluginException(sprintf('Failed to move staged test directory into "%s"; rolled back "%s".', $plan->testsRelativeDir, $plan->pluginRelativeDir));
				}
			}
		} catch (\Throwable $exception) {
			if ($pluginMoved) {
				$this->removeDirectory($pluginTargetPath);
			}
			if ($exception instanceof PluginException) {
				throw $exception;
			}

			throw new PluginException(sprintf('Scaffolding write failed: %s', $exception->getMessage()), 0, $exception);
		} finally {
			$this->removeDirectory($stagingRoot);
		}

		return $plannedRelativePaths;
	}

	/**
	 * @param list<string> $allowedPrefixes
	 */
	private function assertAllowedTreeRoot(string $relativeDir, array $allowedPrefixes): void
	{
		$this->assertSafeRelativeFilePath($relativeDir);
		foreach ($allowedPrefixes as $prefix) {
			if (str_starts_with($relativeDir, $prefix.'/')) {
				return;
			}
		}

		throw new PluginException(sprintf('Target directory "%s" is outside allowed roots (%s).', $relativeDir, implode(', ', $allowedPrefixes)));
	}

	private function resolveAndValidateTargetPath(string $realProjectDir, string $relativeDir): string
	{
		$segments = explode('/', $relativeDir);
		$current = $realProjectDir;
		$nearestExisting = $realProjectDir;

		foreach ($segments as $segment) {
			$current .= '/'.$segment;
			if (is_link($current)) {
				throw new PluginException(sprintf('Refusing to write through symlink at "%s".', $current));
			}
			if (file_exists($current)) {
				$nearestExisting = $current;
			}
		}

		$realNearest = realpath($nearestExisting);
		if (false === $realNearest || ($realNearest !== $realProjectDir && !str_starts_with($realNearest, $realProjectDir.DIRECTORY_SEPARATOR))) {
			throw new PluginException(sprintf('Target path "%s" escapes project root "%s".', $relativeDir, $realProjectDir));
		}

		if (file_exists($current) || is_link($current)) {
			throw new PluginException(sprintf('Target directory "%s" already exists; refusing to overwrite.', $relativeDir));
		}

		return $current;
	}

	private function assertSafeStagingBase(string $realProjectDir): void
	{
		$current = $realProjectDir;
		$nearestExisting = $realProjectDir;

		foreach (['var', 'scaffold'] as $segment) {
			$current .= '/'.$segment;
			if (is_link($current)) {
				throw new PluginException(sprintf('Refusing to stage files through symlink at "%s".', $current));
			}
			if (file_exists($current)) {
				if (!is_dir($current)) {
					throw new PluginException(sprintf('Staging path "%s" exists and is not a directory.', $current));
				}
				$nearestExisting = $current;
			}
		}

		$realNearest = realpath($nearestExisting);
		if (false === $realNearest || ($realNearest !== $realProjectDir && !str_starts_with($realNearest, $realProjectDir.DIRECTORY_SEPARATOR))) {
			throw new PluginException(sprintf('Staging directory escapes project root "%s".', $realProjectDir));
		}
	}

	private function assertSafeRelativeFilePath(string $relativePath): void
	{
		if ('' === $relativePath || str_contains($relativePath, "\0") || str_starts_with($relativePath, '/') || str_starts_with($relativePath, '\\')) {
			throw new PluginException(sprintf('Unsafe scaffold file path "%s".', $relativePath));
		}

		$normalized = str_replace('\\', '/', $relativePath);
		foreach (explode('/', $normalized) as $segment) {
			if ('' === $segment || '.' === $segment || '..' === $segment) {
				throw new PluginException(sprintf('Unsafe path segment in "%s".', $relativePath));
			}
		}
	}

	private function writeStagedFile(string $stagingDir, string $relativePath, string $contents): void
	{
		$fullPath = $stagingDir.'/'.$relativePath;
		$this->ensureDirectory(dirname($fullPath));

		if (false === file_put_contents($fullPath, $contents)) {
			throw new PluginException(sprintf('Failed to write staged file "%s".', $relativePath));
		}
		chmod($fullPath, 0o644);
	}

	private function ensureDirectory(string $dir): void
	{
		if (is_dir($dir)) {
			return;
		}
		if (!mkdir($dir, 0o755, true) && !is_dir($dir)) {
			throw new PluginException(sprintf('Failed to create directory "%s".', $dir));
		}
		chmod($dir, 0o755);
	}

	private function atomicRename(string $from, string $to): bool
	{
		if (null !== $this->renamer) {
			return ($this->renamer)($from, $to);
		}

		return @rename($from, $to);
	}

	private function removeDirectory(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$items = scandir($dir);
		if (false === $items) {
			return;
		}
		foreach ($items as $item) {
			if ('.' === $item || '..' === $item) {
				continue;
			}
			$path = $dir.'/'.$item;
			if (is_link($path) || is_file($path)) {
				@unlink($path);
			} elseif (is_dir($path)) {
				$this->removeDirectory($path);
			}
		}
		@rmdir($dir);
	}
}
