<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AiAuthoringGenerateResult
{
	/**
	 * @param array<string,list<array<string,mixed>>> $candidateTree
	 * @param array<string,mixed>                     $diff
	 * @param list<string>                            $warnings
	 * @param array<string,int>                       $usage
	 * @param list<array<string,mixed>>               $complianceFindings
	 */
	public function __construct(
		public string $proposalId,
		public string $summary,
		public array $candidateTree,
		public array $diff,
		public string $previewHtml,
		public array $warnings,
		public int $baseVersion,
		public array $usage = [],
		public array $complianceFindings = [],
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'proposalId' => $this->proposalId,
			'summary' => $this->summary,
			'candidateTree' => $this->candidateTree,
			'diff' => $this->diff,
			'previewHtml' => $this->previewHtml,
			'warnings' => $this->warnings,
			'baseVersion' => $this->baseVersion,
			'usage' => $this->usage,
			'complianceFindings' => $this->complianceFindings,
		];
	}
}
