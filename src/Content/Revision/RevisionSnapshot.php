<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

/**
 * Immutable block-tree + settings content of one state (draft or published).
 * `blocks` is null for settings-only targets (e.g. a site's home settings).
 */
final readonly class RevisionSnapshot
{
	/**
	 * @param array<string,mixed>|null $blocks
	 * @param array<string,mixed>      $settings
	 */
	public function __construct(
		public ?array $blocks,
		public array $settings,
	) {
	}

	/** @param array{blocks?:array<string,mixed>|null, settings?:array<string,mixed>} $data */
	public static function fromArray(array $data): self
	{
		return new self(
			is_array($data['blocks'] ?? null) ? $data['blocks'] : null,
			is_array($data['settings'] ?? null) ? $data['settings'] : [],
		);
	}

	/** @return array{blocks:array<string,mixed>|null, settings:array<string,mixed>} */
	public function toArray(): array
	{
		return ['blocks' => $this->blocks, 'settings' => $this->settings];
	}

	public function hash(): string
	{
		return CanonicalJson::hash($this->toArray());
	}
}
