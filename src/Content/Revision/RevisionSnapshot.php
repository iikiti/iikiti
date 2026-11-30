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
	 * @param array<string,mixed>|null               $blocks
	 * @param array<string,mixed>                    $settings
	 * @param array<string,array<string,mixed>>|null $localizedBlocks
	 */
	public function __construct(
		public ?array $blocks,
		public array $settings,
		public ?array $localizedBlocks = null,
	) {
	}

	/** @param array{blocks?:array<string,mixed>|null, settings?:array<string,mixed>, localizedBlocks?:array<string,array<string,mixed>>|null} $data */
	public static function fromArray(array $data): self
	{
		$rawLocalized = $data['localizedBlocks'] ?? null;

		return new self(
			is_array($data['blocks'] ?? null) ? $data['blocks'] : null,
			is_array($data['settings'] ?? null) ? $data['settings'] : [],
			is_array($rawLocalized) ? $rawLocalized : null,
		);
	}

	/** @return array{blocks:array<string,mixed>|null, settings:array<string,mixed>, localizedBlocks?:array<string,array<string,mixed>>} */
	public function toArray(): array
	{
		$out = ['blocks' => $this->blocks, 'settings' => $this->settings];
		if (null !== $this->localizedBlocks) {
			$out['localizedBlocks'] = $this->localizedBlocks;
		}

		return $out;
	}

	public function hash(): string
	{
		return CanonicalJson::hash($this->toArray());
	}
}
