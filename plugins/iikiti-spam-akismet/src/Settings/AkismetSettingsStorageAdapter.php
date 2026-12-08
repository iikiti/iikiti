<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Settings;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use iikiti\CMS\Settings\SettingsSecretFilter;
use iikiti\Extension\SpamAkismet\Spam\AkismetFormSpamLayer;

final readonly class AkismetSettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const KEY = 'akismet_site_configs';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private SiteRepository $sites,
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
		// Serialized by settings_state_meta FOR UPDATE in SettingsManager.
	}

	#[\Override]
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array
	{
		$table = $this->tableNames->resolve('akismet_site_configs');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT enabled, blog_url, fail_mode, send_feedback, firewall_strike_on_fail, test_mode FROM %s WHERE site_id = :siteId LIMIT 1', $table),
			['siteId' => $targetId],
		);
		$site = $this->sites->find($targetId, null, null, ['filterBySite' => false]);
		$configured = $site instanceof Site && $this->secretsApi->has($site, AkismetFormSpamLayer::SECRET_KEY_NAME);

		if (!is_array($row)) {
			return [
				'apiKey' => [SettingsSecretFilter::REDACTED_KEY => true, 'configured' => $configured],
			];
		}

		return [
			'enabled' => (bool) ($row['enabled'] ?? false),
			'blogUrl' => is_string($row['blog_url'] ?? null) ? $row['blog_url'] : '',
			'failMode' => is_string($row['fail_mode'] ?? null) ? $row['fail_mode'] : 'open',
			'sendFeedback' => (bool) ($row['send_feedback'] ?? true),
			'firewallStrikeOnFail' => (bool) ($row['firewall_strike_on_fail'] ?? true),
			'testMode' => (bool) ($row['test_mode'] ?? false),
			'apiKey' => [SettingsSecretFilter::REDACTED_KEY => true, 'configured' => $configured],
		];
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
		$site = $this->sites->find($targetId, null, null, ['filterBySite' => false]);
		if ($site instanceof Site) {
			if (in_array('apiKey', $clearedSecretKeys, true)) {
				$this->secretsApi->delete($site, AkismetFormSpamLayer::SECRET_KEY_NAME);
			} elseif (in_array('apiKey', $rotatedSecretKeys, true) && is_string($values['apiKey'] ?? null) && '' !== trim($values['apiKey'])) {
				$apiKey = trim($values['apiKey']);
				try {
					$this->secretsApi->set($site, AkismetFormSpamLayer::SECRET_KEY_NAME, $apiKey);
				} finally {
					sodium_memzero($apiKey);
				}
			}
		}

		$table = $this->tableNames->resolve('akismet_site_configs');
		$blogUrl = is_string($values['blogUrl'] ?? null) && '' !== trim($values['blogUrl']) ? trim($values['blogUrl']) : null;
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, enabled, blog_url, fail_mode, send_feedback, firewall_strike_on_fail, test_mode, updated_at) '.
				'VALUES (:siteId, :enabled, :blogUrl, :failMode, :sendFeedback, :strike, :testMode, NOW()) '.
				'ON CONFLICT (site_id) DO UPDATE SET '.
				'enabled = EXCLUDED.enabled, blog_url = EXCLUDED.blog_url, fail_mode = EXCLUDED.fail_mode, '.
				'send_feedback = EXCLUDED.send_feedback, firewall_strike_on_fail = EXCLUDED.firewall_strike_on_fail, '.
				'test_mode = EXCLUDED.test_mode, updated_at = NOW()',
				$table,
			),
			[
				'siteId' => $targetId,
				'enabled' => true === ($values['enabled'] ?? false) ? 'true' : 'false',
				'blogUrl' => $blogUrl,
				'failMode' => is_string($values['failMode'] ?? null) ? $values['failMode'] : 'open',
				'sendFeedback' => false !== ($values['sendFeedback'] ?? true) ? 'true' : 'false',
				'strike' => false !== ($values['firewallStrikeOnFail'] ?? true) ? 'true' : 'false',
				'testMode' => true === ($values['testMode'] ?? false) ? 'true' : 'false',
			],
		);
	}
}
