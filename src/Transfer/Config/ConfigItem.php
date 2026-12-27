<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

/**
 * Canonical, environment-independent representation of a promotable config or
 * opted-in content item. Raw secret values are never stored in `$payload`.
 */
final readonly class ConfigItem
{
	/**
	 * @param array<string, mixed> $payload    canonically sorted data (no numeric DB IDs, no raw secrets)
	 * @param list<string>         $secretRefs names of secrets referenced by placeholder `{secretRef: "..."}`
	 */
	public function __construct(
		public string $type,
		public string $key,
		public string $displayKey,
		public string $siteKey,
		public array $payload,
		public string $hash,
		public array $secretRefs = [],
		public ?\DateTimeImmutable $updatedAt = null,
	) {
	}

	public function ref(): ConfigRef
	{
		return new ConfigRef($this->type, $this->key, $this->siteKey);
	}

	public function compositeKey(): string
	{
		return $this->ref()->id();
	}

	/**
	 * Builds a ConfigItem computing the deterministic SHA-256 hash over the
	 * canonicalized JSON payload.
	 *
	 * @param array<string, mixed> $payload
	 * @param list<string>         $secretRefs
	 */
	public static function fromPayload(
		string $type,
		string $key,
		string $displayKey,
		string $siteKey,
		array $payload,
		array $secretRefs = [],
		?\DateTimeImmutable $updatedAt = null,
	): self {
		$canonical = CanonicalSerializer::canonicalize($payload);
		$hash = CanonicalSerializer::hash($canonical);

		return new self(
			type: $type,
			key: $key,
			displayKey: $displayKey,
			siteKey: $siteKey,
			payload: $canonical,
			hash: $hash,
			secretRefs: array_values(array_unique($secretRefs)),
			updatedAt: $updatedAt,
		);
	}

	/** @return array<string, mixed> */
	public function toManifestArray(): array
	{
		$data = [
			'displayKey' => $this->displayKey,
			'key' => $this->key,
			'payload' => $this->payload,
			'siteKey' => $this->siteKey,
			'type' => $this->type,
		];
		if ([] !== $this->secretRefs) {
			$data['secretRefs'] = $this->secretRefs;
		}

		return CanonicalSerializer::canonicalize($data);
	}
}
