<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Shared serialization, validation, dependency, and apply contract for GitOps
 * config-as-code, environment promotion, and automatic sync.
 */
#[AutoconfigureTag('iikiti.config_codec')]
interface ConfigCodecInterface
{
	/** Stable short type name (e.g. `content_type`, `template`, `pipeline`). */
	public function getType(): string;

	public function getScope(): ConfigScope;

	/**
	 * Returns `false` for runtime/content codecs (e.g. `content_release`, `page`)
	 * that should be excluded from `iikiti:config:*` GitOps manifests.
	 */
	public function isGitOpsEligible(): bool;

	/** @return iterable<object> */
	public function list(?Site $site = null): iterable;

	public function normalize(object $item): ConfigItem;

	/**
	 * Looks up the current persisted item matching `$ref` and returns its
	 * normalized `ConfigItem`, or `null` when absent. Used for real post-apply
	 * `target_hash` calculation and server-side CAS conflict detection.
	 */
	public function findAndNormalize(ConfigRef $ref): ?ConfigItem;

	/** @return list<ConfigRef> */
	public function dependencies(ConfigItem $item): array;

	/** @return list<string> validation violation messages (empty when valid) */
	public function validate(ConfigItem $item): array;

	public function apply(ConfigItem $item, ApplyContext $context): void;

	public function delete(ConfigRef $ref, ApplyContext $context): void;

	/** @return array<string, mixed> JSON Schema (Draft 2020-12) for the item payload */
	public function getJsonSchema(): array;
}
