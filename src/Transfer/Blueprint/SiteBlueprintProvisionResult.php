<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Blueprint;

final readonly class SiteBlueprintProvisionResult
{
	/**
	 * @param array<string, int>                                         $importedCounts
	 * @param list<string>                                               $activatedPlugins
	 * @param list<array{slug: string, reason: string}>                  $skippedPlugins
	 * @param list<array{message: string, details: array<string,mixed>}> $warnings
	 */
	public function __construct(
		public int $siteId,
		public string $siteName,
		public string $domain,
		public string $blueprintSlug,
		public array $importedCounts,
		public array $activatedPlugins,
		public array $skippedPlugins,
		public array $warnings,
		public string $editorUrl,
		public string $adminTourId,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'siteId' => (string) $this->siteId,
			'siteName' => $this->siteName,
			'domain' => $this->domain,
			'blueprintSlug' => $this->blueprintSlug,
			'importedCounts' => $this->importedCounts,
			'activatedPlugins' => $this->activatedPlugins,
			'skippedPlugins' => $this->skippedPlugins,
			'warnings' => $this->warnings,
			'editorUrl' => $this->editorUrl,
			'adminTourId' => $this->adminTourId,
		];
	}
}
