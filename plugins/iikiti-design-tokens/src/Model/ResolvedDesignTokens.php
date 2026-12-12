<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Model;

/**
 * Resolved effective design tokens for a Site after applying inheritance:
 * Defaults -> SiteGroup(s) (priority ASC, id ASC) -> Site overrides.
 */
final readonly class ResolvedDesignTokens
{
	/**
	 * @param array<string, mixed>       $tokens        Fully resolved token tree (no unresolved palette refs)
	 * @param array<string, string>      $provenance    Dot-path => source ('default' | 'site_group:<id>:<name>' | 'site:<id>')
	 * @param list<array<string, mixed>> $fontFaces     Merged DAM WOFF2 font-face declarations
	 * @param list<array<string, mixed>> $appliedLayers Ordered list of layers applied
	 */
	public function __construct(
		public array $tokens,
		public array $provenance,
		public array $fontFaces,
		public bool $enforceWcagAa,
		public bool $hasCustomOverrides,
		public array $appliedLayers = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'tokens' => $this->tokens,
			'provenance' => $this->provenance,
			'fontFaces' => $this->fontFaces,
			'enforceWcagAa' => $this->enforceWcagAa,
			'hasCustomOverrides' => $this->hasCustomOverrides,
			'appliedLayers' => $this->appliedLayers,
		];
	}
}
