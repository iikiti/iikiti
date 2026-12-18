<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Dto;

final readonly class ImportSource
{
	/**
	 * @param array<string, mixed> $remoteConfig
	 */
	public function __construct(
		public string $inputMode,
		public string $stagingDir,
		public ?string $primaryFilePath = null,
		public ?string $extractedDir = null,
		public ?string $remoteBaseUrl = null,
		public array $remoteConfig = [],
		public ?int $runId = null,
		#[\SensitiveParameter]
		public ?string $authHeader = null,
	) {
	}

	public function resolveLocalPath(string $relativePath): ?string
	{
		$root = $this->extractedDir ?? $this->stagingDir;
		$realRoot = realpath($root);
		if (false === $realRoot) {
			return null;
		}
		$cleaned = str_replace('\\', '/', trim($relativePath));
		$cleaned = ltrim($cleaned, '/');
		if ('' === $cleaned || str_contains($cleaned, "\0")) {
			return null;
		}
		$candidate = $realRoot.'/'.$cleaned;
		$realCandidate = realpath($candidate);
		if (false === $realCandidate || !is_file($realCandidate)) {
			return null;
		}
		if (!str_starts_with($realCandidate, $realRoot.DIRECTORY_SEPARATOR)) {
			return null;
		}

		return $realCandidate;
	}
}
