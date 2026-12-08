<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use iikiti\CMS\Settings\SettingsSecretFilter;

/**
 * Default settings storage adapter backed by Application/Site `configuration`
 * and User `preferences` DbObject properties, with all `sensitive: true` fields
 * stored encrypted at rest via {@see SecretsApi} (never in plaintext JSON).
 */
final readonly class DbObjectSettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const KEY = 'db_object';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private SecretsApi $secretsApi,
	) {
	}

	#[\Override]
	public function key(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function lock(SettingsSchema $schema, SettingsScope $scope, int $targetId): void
	{
		$this->connection->fetchOne(
			sprintf('SELECT id FROM %s WHERE id = :id FOR UPDATE', $this->tableNames->resolve('object_identity')),
			['id' => $targetId],
		);
		$target = $this->loadTarget($scope, $targetId);
		if (null !== $target) {
			$this->entityManager->refresh($target);
		}
	}

	#[\Override]
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array
	{
		$target = $this->loadTarget($scope, $targetId);
		if (null === $target) {
			return [];
		}

		$data = $this->extractFromTarget($schema, $scope, $target);
		foreach ($schema->fields as $field) {
			if (!$field->sensitive) {
				continue;
			}
			// Never expose raw plaintext from legacy config; report encrypted secret status via SecretsApi.
			$configured = $this->secretsApi->has($target, self::secretPropertyName($schema->namespace, $field->key));
			$data[$field->key] = [
				SettingsSecretFilter::REDACTED_KEY => true,
				'configured' => $configured,
			];
		}

		return $data;
	}

	#[\Override]
	public function write(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $values,
		array $rotatedSecretKeys = [],
		array $clearedSecretKeys = [],
	): void {
		$target = $this->loadTarget($scope, $targetId);
		if (null === $target) {
			throw new \RuntimeException(sprintf('Settings target %s #%d not found.', $scope->value, $targetId));
		}

		$plainValues = $values;
		foreach ($schema->fields as $field) {
			if (!$field->sensitive) {
				continue;
			}
			// Strip sensitive keys from plaintext configuration/preferences JSON unconditionally.
			unset($plainValues[$field->key]);

			$secretProp = self::secretPropertyName($schema->namespace, $field->key);
			if (in_array($field->key, $clearedSecretKeys, true)) {
				$this->secretsApi->delete($target, $secretProp);
			} elseif (in_array($field->key, $rotatedSecretKeys, true) && array_key_exists($field->key, $values)) {
				$secretVal = $values[$field->key];
				if (null !== $secretVal && '' !== $secretVal) {
					$this->secretsApi->set($target, $secretProp, $secretVal);
				}
			}
		}

		if (SettingsScope::User === $scope && $target instanceof User) {
			$prefs = $target->getPreferences();
			if (null !== $schema->pluginSlug) {
				$prefs->setPluginConfiguration($schema->pluginSlug, $plainValues);
			} elseif (null !== $schema->configKey) {
				$prefs->set($schema->configKey, $plainValues);
			} else {
				foreach ($plainValues as $k => $v) {
					$prefs->set($k, $v);
				}
			}
			$target->setPreferences($prefs);

			return;
		}

		if ($target instanceof Site || $target instanceof Application) {
			$config = $target->getConfiguration();
			if (null !== $schema->pluginSlug) {
				$config->setPluginConfiguration($schema->pluginSlug, $plainValues);
			} elseif (null !== $schema->configKey) {
				$config->set($schema->configKey, $plainValues);
			} else {
				foreach ($plainValues as $k => $v) {
					$config->set($k, $v);
				}
			}
			$target->setConfiguration($config);
		}
	}

	public static function secretPropertyName(string $namespace, string $fieldKey): string
	{
		$safeNs = preg_replace('/[^a-zA-Z0-9._-]/', '_', $namespace) ?? $namespace;
		$safeKey = preg_replace('/[^a-zA-Z0-9._-]/', '_', $fieldKey) ?? $fieldKey;

		return sprintf('settings.%s.%s', $safeNs, $safeKey);
	}

	private function loadTarget(SettingsScope $scope, int $targetId): ?DbObject
	{
		$class = match ($scope) {
			SettingsScope::Application => Application::class,
			SettingsScope::Site => Site::class,
			SettingsScope::User => User::class,
		};
		$entity = $this->entityManager->find($class, $targetId);

		return $entity instanceof DbObject ? $entity : null;
	}

	/** @return array<string,mixed> */
	private function extractFromTarget(SettingsSchema $schema, SettingsScope $scope, DbObject $target): array
	{
		if (SettingsScope::User === $scope && $target instanceof User) {
			$prefs = $target->getPreferences();
			if (null !== $schema->pluginSlug) {
				return (array) $prefs->getPluginConfiguration($schema->pluginSlug);
			}
			if (null !== $schema->configKey) {
				$raw = $prefs->get($schema->configKey);

				return is_array($raw) ? $raw : [];
			}

			return (array) $prefs->getJson();
		}

		if ($target instanceof Site || $target instanceof Application) {
			$config = $target->getConfiguration();
			if (null !== $schema->pluginSlug) {
				return (array) $config->getPluginConfiguration($schema->pluginSlug);
			}
			if (null !== $schema->configKey) {
				$raw = $config->get($schema->configKey);

				return is_array($raw) ? $raw : [];
			}

			return (array) $config->getJson();
		}

		return [];
	}
}
