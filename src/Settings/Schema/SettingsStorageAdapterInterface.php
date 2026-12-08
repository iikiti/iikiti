<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Persists and loads settings values for a {@see SettingsSchema}.
 * The default adapter stores non-sensitive values on Application/Site/User DbObjects
 * and sensitive values encrypted via {@see \iikiti\CMS\Secrets\SecretsApi};
 * plugins with custom settings tables can register a keyed adapter.
 */
#[AutoconfigureTag('iikiti.cms.settings_storage_adapter')]
interface SettingsStorageAdapterInterface
{
	public function key(): string;

	/**
	 * Acquires any underlying target row lock (e.g. `object_identity FOR UPDATE`)
	 * inside SettingsManager's transaction BEFORE `read()` is called.
	 */
	public function lock(SettingsSchema $schema, SettingsScope $scope, int $targetId): void;

	/**
	 * @return array<string,mixed>
	 */
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array;

	/**
	 * Called inside SettingsManager's locked transaction.
	 *
	 * @param array<string,mixed> $values
	 * @param list<string>        $rotatedSecretKeys sensitive keys carrying new plaintext values to encrypt
	 * @param list<string>        $clearedSecretKeys sensitive keys to delete from secret storage
	 */
	public function write(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $values,
		array $rotatedSecretKeys = [],
		array $clearedSecretKeys = [],
	): void;
}
