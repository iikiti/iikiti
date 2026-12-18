<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Blueprint;

final readonly class SiteBlueprint
{
	/**
	 * @param list<string>              $recommendedPlugins
	 * @param list<string>              $highlights
	 * @param list<array<string,mixed>> $tourStepsAdmin
	 * @param list<array<string,mixed>> $tourStepsEditor
	 */
	public function __construct(
		public string $slug,
		public string $name,
		public string $tagline,
		public string $description,
		public string $category,
		public string $icon,
		public array $recommendedPlugins,
		public array $highlights,
		public string $bundlePath,
		public array $tourStepsAdmin = [],
		public array $tourStepsEditor = [],
	) {
	}

	/**
	 * @param array<string, int>                                                                    $recordCounts
	 * @param list<array{slug: string, name: string, installed: bool, activeByDefault?: bool}>|null $plugins
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(array $recordCounts = [], ?array $plugins = null): array
	{
		return [
			'slug' => $this->slug,
			'name' => $this->name,
			'tagline' => $this->tagline,
			'description' => $this->description,
			'category' => $this->category,
			'icon' => $this->icon,
			'recommendedPlugins' => $plugins ?? array_map(
				static fn (string $slug): array => ['slug' => $slug, 'installed' => false, 'name' => $slug],
				$this->recommendedPlugins,
			),
			'highlights' => $this->highlights,
			'recordCounts' => $recordCounts,
			'adminTourId' => sprintf('blueprint:%s:admin', $this->slug),
			'editorTourId' => sprintf('blueprint:%s:editor', $this->slug),
			'tourStepsAdmin' => $this->tourStepsAdmin,
			'tourStepsEditor' => $this->tourStepsEditor,
		];
	}
}
