<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup;

/**
 * Filesystem backup destination stored outside the web root.
 */
final class LocalBackupDestination implements BackupDestinationInterface
{
	public function __construct(
		private readonly string $rootDir,
		private readonly string $name = 'local',
	) {
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function put(string $path, $stream): void
	{
		$target = $this->resolvePath($path);
		$dir = dirname($target);
		if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
			throw new \RuntimeException(sprintf('Unable to create backup directory "%s".', $dir));
		}

		$out = fopen($target, 'wb');
		if (false === $out) {
			throw new \RuntimeException(sprintf('Unable to open "%s" for writing.', $target));
		}
		try {
			stream_copy_to_stream($stream, $out);
		} finally {
			fclose($out);
		}
		@chmod($target, 0o600);
	}

	public function get(string $path)
	{
		$target = $this->resolvePath($path);
		$stream = fopen($target, 'rb');
		if (false === $stream) {
			throw new \RuntimeException(sprintf('Backup artifact "%s" could not be opened.', $path));
		}

		return $stream;
	}

	public function exists(string $path): bool
	{
		return is_file($this->resolvePath($path));
	}

	public function list(string $prefix = ''): array
	{
		if (!is_dir($this->rootDir)) {
			return [];
		}
		$results = [];
		$rootLen = strlen(rtrim($this->rootDir, DIRECTORY_SEPARATOR)) + 1;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->rootDir, \FilesystemIterator::SKIP_DOTS),
		);
		/** @var \SplFileInfo $file */
		foreach ($iterator as $file) {
			if (!$file->isFile()) {
				continue;
			}
			$rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), $rootLen));
			if ('' === $prefix || str_starts_with($rel, $prefix)) {
				$results[] = $rel;
			}
		}
		sort($results, SORT_STRING);

		return $results;
	}

	public function delete(string $path): void
	{
		$target = $this->resolvePath($path);
		if (is_file($target)) {
			@unlink($target);
		}
	}

	public function lastModified(string $path): ?\DateTimeImmutable
	{
		$target = $this->resolvePath($path);
		if (!is_file($target)) {
			return null;
		}
		$mtime = filemtime($target);

		return false !== $mtime ? new \DateTimeImmutable('@'.$mtime)->setTimezone(new \DateTimeZone('UTC')) : null;
	}

	private function resolvePath(string $path): string
	{
		if (str_contains($path, "\0") || 1 === preg_match('/[\x00-\x1f\x7f]/', $path)) {
			throw new \InvalidArgumentException('Backup path contains forbidden control characters.');
		}
		$clean = ltrim(str_replace('\\', '/', $path), '/');
		if ('' === $clean || str_contains($clean, '..')) {
			throw new \InvalidArgumentException(sprintf('Invalid backup path "%s".', $path));
		}

		$root = rtrim($this->rootDir, DIRECTORY_SEPARATOR);
		$target = $root.'/'.$clean;
		if (is_link($target)) {
			throw new \InvalidArgumentException(sprintf('Backup path "%s" must not be a symlink.', $path));
		}

		$realRoot = realpath($root);
		if (false !== $realRoot) {
			$prefix = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
			$existingTarget = realpath($target);
			if (false !== $existingTarget && !str_starts_with($existingTarget, $prefix)) {
				throw new \InvalidArgumentException(sprintf('Backup path "%s" escapes destination root.', $path));
			}
			$parentReal = realpath(dirname($target));
			if (false !== $parentReal && $parentReal !== $realRoot && !str_starts_with($parentReal, $prefix)) {
				throw new \InvalidArgumentException(sprintf('Backup parent directory for "%s" escapes destination root.', $path));
			}
		}

		return $target;
	}
}
