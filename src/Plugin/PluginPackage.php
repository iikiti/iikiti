<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

/**
 * A verified plugin package that has been downloaded to the local cache.
 */
final readonly class PluginPackage
{
	/**
	 * @param array<string,mixed>|null $externalMetadata non-secret external source tracking metadata
	 */
	public function __construct(
		public string $slug,
		public string $version,
		public string $filePath,
		public PluginSource $source,
		public PluginState $state,
		public ?string $checksum = null,
		public ?string $signature = null,
		public ?string $signedBy = null,
		public ?array $externalMetadata = null,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toInstallInfoArray(?string $installedAt = null): array
	{
		$data = [
			'slug' => $this->slug,
			'version' => $this->version,
			'source' => $this->source->value,
			'checksum' => $this->checksum,
			'signature' => $this->signature,
			'signed_by' => $this->signedBy,
			'state' => $this->state->value,
			'installed_at' => $installedAt ?? new \DateTimeImmutable()->format(\DateTimeInterface::ATOM),
		];
		if (null !== $this->externalMetadata) {
			$data['external_metadata'] = $this->externalMetadata;
		}

		return $data;
	}
}
