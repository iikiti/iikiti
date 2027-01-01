<?php

declare(strict_types=1);

namespace iikiti\CMS\Service\Log;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Read-only, path-confined, tail-bounded reader for Monolog log files under
 * `%kernel.logs_dir%` with automatic secret/token redaction.
 */
final readonly class SystemLogReader
{
	private const string CHANNEL_PATTERN = '/^[A-Za-z0-9_-]+$/';
	private const int MAX_TAIL_BYTES = 262144; // 256 KiB

	public function __construct(
		#[Autowire('%kernel.logs_dir%')]
		private string $logsDir,
	) {
	}

	/**
	 * @return list<array{channel: string, filename: string, sizeBytes: int, modifiedAt: string}>
	 */
	public function listChannels(): array
	{
		$realDir = realpath($this->logsDir);
		if (false === $realDir || !is_dir($realDir)) {
			return [];
		}

		$entries = scandir($realDir);
		if (false === $entries) {
			return [];
		}

		$channels = [];
		foreach ($entries as $entry) {
			if (!str_ends_with($entry, '.log')) {
				continue;
			}
			$stem = substr($entry, 0, -4);
			if (1 !== preg_match(self::CHANNEL_PATTERN, $stem)) {
				continue;
			}
			$path = $realDir.DIRECTORY_SEPARATOR.$entry;
			if (is_link($path) || !is_file($path)) {
				continue;
			}
			$size = filesize($path);
			$mtime = filemtime($path);
			$channels[] = [
				'channel' => $stem,
				'filename' => $entry,
				'sizeBytes' => false !== $size ? $size : 0,
				'modifiedAt' => false !== $mtime ? gmdate(\DateTimeInterface::ATOM, $mtime) : '',
			];
		}

		usort($channels, static fn (array $a, array $b): int => strcmp($a['channel'], $b['channel']));

		return $channels;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function readChannel(
		string $channel,
		int $limit = 100,
		?string $level = null,
		?string $correlationId = null,
		?string $search = null,
	): array {
		if (1 !== preg_match(self::CHANNEL_PATTERN, $channel)) {
			throw new \InvalidArgumentException(sprintf('Invalid log channel "%s".', $channel));
		}

		$realDir = realpath($this->logsDir);
		if (false === $realDir || !is_dir($realDir)) {
			throw new \RuntimeException('Logs directory is unavailable.');
		}

		$candidate = $this->logsDir.DIRECTORY_SEPARATOR.$channel.'.log';
		if (is_link($candidate)) {
			throw new \InvalidArgumentException('Symlink log files are not permitted.');
		}
		$realFile = realpath($candidate);
		if (false === $realFile || !is_file($realFile)) {
			throw new \OutOfBoundsException(sprintf('Log channel "%s" not found.', $channel));
		}
		if (!str_starts_with($realFile, $realDir.DIRECTORY_SEPARATOR)) {
			throw new \InvalidArgumentException('Log file escapes logs directory.');
		}

		$rawTail = $this->readTail($realFile, self::MAX_TAIL_BYTES);
		$rawLines = preg_split('/\r?\n/', $rawTail);
		$lines = array_reverse(false !== $rawLines ? $rawLines : []);

		$cap = max(1, min(200, $limit));
		$levelFilter = null !== $level && '' !== trim($level) ? strtoupper(trim($level)) : null;
		$corrFilter = null !== $correlationId && '' !== trim($correlationId) ? trim($correlationId) : null;
		$searchFilter = null !== $search && '' !== trim($search) ? mb_strtolower(trim($search)) : null;

		$results = [];
		foreach ($lines as $line) {
			if ('' === trim($line)) {
				continue;
			}
			$redacted = $this->redactLine($line);
			$decoded = json_decode($redacted, true);
			if (is_array($decoded)) {
				$entryLevel = is_string($decoded['level_name'] ?? null) ? strtoupper($decoded['level_name']) : '';
				if (null !== $levelFilter && $entryLevel !== $levelFilter) {
					continue;
				}
				if (null !== $corrFilter && !str_contains($redacted, $corrFilter)) {
					continue;
				}
				if (null !== $searchFilter && !str_contains(mb_strtolower($redacted), $searchFilter)) {
					continue;
				}
				$results[] = $decoded;
			} else {
				if (null !== $levelFilter && !str_contains(strtoupper($redacted), $levelFilter)) {
					continue;
				}
				if (null !== $corrFilter && !str_contains($redacted, $corrFilter)) {
					continue;
				}
				if (null !== $searchFilter && !str_contains(mb_strtolower($redacted), $searchFilter)) {
					continue;
				}
				$results[] = ['raw' => $redacted];
			}

			if (count($results) >= $cap) {
				break;
			}
		}

		return $results;
	}

	private function readTail(string $path, int $maxBytes): string
	{
		if ($maxBytes < 1) {
			return '';
		}
		$handle = @fopen($path, 'rb');
		if (false === $handle) {
			return '';
		}
		try {
			$size = fstat($handle)['size'] ?? 0;
			if ($size > $maxBytes) {
				fseek($handle, -$maxBytes, \SEEK_END);
			}
			$content = fread($handle, $maxBytes);

			return false !== $content ? $content : '';
		} finally {
			fclose($handle);
		}
	}

	private function redactLine(string $line): string
	{
		$patterns = [
			'/Bearer\s+[A-Za-z0-9._\-]+/i' => 'Bearer [REDACTED]',
			'/iik_(?:api|mcp)_[A-Za-z0-9]+/' => '[REDACTED_TOKEN]',
			'/v2_[A-Za-z0-9_\-]+/' => '[REDACTED_TOKEN]',
			'/"(password|secret|token|apiKey|api_key|authorization)"\s*:\s*"[^"]*"/i' => '"$1":"[REDACTED]"',
		];

		return preg_replace(array_keys($patterns), array_values($patterns), $line) ?? $line;
	}
}
