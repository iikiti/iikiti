<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Dto;

final readonly class BrandLintReport
{
	/**
	 * @param list<BrandLintFinding> $findings
	 * @param array<string, int>     $countsByCategory
	 */
	public function __construct(
		public array $findings,
		public string $contentHash,
		public int $errorCount,
		public int $warningCount,
		public array $countsByCategory,
		public bool $hasPiiErrors,
		public string $locale = '',
	) {
	}

	/**
	 * @param list<BrandLintFinding> $findings
	 */
	public static function fromFindings(array $findings, string $contentHash, string $locale = ''): self
	{
		$errorCount = 0;
		$warningCount = 0;
		$hasPiiErrors = false;
		$counts = [
			BrandLintFinding::CATEGORY_GLOSSARY => 0,
			BrandLintFinding::CATEGORY_PII => 0,
			BrandLintFinding::CATEGORY_REGULATORY => 0,
			BrandLintFinding::CATEGORY_TONE => 0,
		];

		foreach ($findings as $finding) {
			$counts[$finding->category] = ($counts[$finding->category] ?? 0) + 1;
			if ($finding->isError()) {
				++$errorCount;
				if (BrandLintFinding::CATEGORY_PII === $finding->category) {
					$hasPiiErrors = true;
				}
			} else {
				++$warningCount;
			}
		}

		return new self(
			findings: $findings,
			contentHash: $contentHash,
			errorCount: $errorCount,
			warningCount: $warningCount,
			countsByCategory: $counts,
			hasPiiErrors: $hasPiiErrors,
			locale: $locale,
		);
	}

	/**
	 * @return array{
	 *     findings: list<array<string, mixed>>,
	 *     contentHash: string,
	 *     errorCount: int,
	 *     warningCount: int,
	 *     countsByCategory: array<string, int>,
	 *     hasPiiErrors: bool,
	 *     locale: string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'findings' => array_map(static fn (BrandLintFinding $f): array => $f->toArray(), $this->findings),
			'contentHash' => $this->contentHash,
			'errorCount' => $this->errorCount,
			'warningCount' => $this->warningCount,
			'countsByCategory' => $this->countsByCategory,
			'hasPiiErrors' => $this->hasPiiErrors,
			'locale' => $this->locale,
		];
	}
}
