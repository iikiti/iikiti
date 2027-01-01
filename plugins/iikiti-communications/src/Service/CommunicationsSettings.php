<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\Communications\Settings\CommunicationsSettingsSchemaProvider;

final readonly class CommunicationsSettings
{
	public function __construct(
		private SettingsManager $settingsManager,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function forSite(int $siteId): array
	{
		if ($siteId <= 0) {
			return [];
		}

		try {
			$result = $this->settingsManager->read(
				SettingsScope::Site,
				$siteId,
				CommunicationsSettingsSchemaProvider::NAMESPACE,
			);

			return is_array($result['values'] ?? null) ? $result['values'] : [];
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * @return array{enabled: bool, templateId: ?int}
	 */
	public function getSenderPolicy(int $siteId, string $senderKey): array
	{
		$values = $this->forSite($siteId);
		$policies = $values['senderPolicies'] ?? [];
		if (!is_array($policies) || !isset($policies[$senderKey]) || !is_array($policies[$senderKey])) {
			return ['enabled' => true, 'templateId' => null];
		}

		$entry = $policies[$senderKey];

		return [
			'enabled' => (bool) ($entry['enabled'] ?? true),
			'templateId' => isset($entry['templateId']) && is_numeric($entry['templateId']) ? (int) $entry['templateId'] : null,
		];
	}

	public function getTrackingStrategy(int $siteId): string
	{
		$values = $this->forSite($siteId);
		$strategy = $values['trackingStrategy'] ?? 'none';

		return is_string($strategy) && '' !== $strategy ? $strategy : 'none';
	}

	public function getPostalAddress(int $siteId): string
	{
		$values = $this->forSite($siteId);
		$addr = $values['postalAddress'] ?? '';

		return is_string($addr) ? trim($addr) : '';
	}

	public function getFromEmail(int $siteId): ?string
	{
		$values = $this->forSite($siteId);
		$email = $values['fromEmail'] ?? null;

		return is_string($email) && '' !== trim($email) ? trim($email) : null;
	}

	public function getFromName(int $siteId): ?string
	{
		$values = $this->forSite($siteId);
		$name = $values['fromName'] ?? null;

		return is_string($name) && '' !== trim($name) ? trim($name) : null;
	}

	public function allowPrivateSmtpHosts(): bool
	{
		try {
			$result = $this->settingsManager->read(
				SettingsScope::Application,
				0,
				CommunicationsSettingsSchemaProvider::NAMESPACE,
			);
			$values = is_array($result['values'] ?? null) ? $result['values'] : [];

			return true === ($values['allowPrivateSmtpHosts'] ?? false);
		} catch (\Throwable) {
			return false;
		}
	}

	public function allowLocalSendmail(): bool
	{
		try {
			$result = $this->settingsManager->read(
				SettingsScope::Application,
				0,
				CommunicationsSettingsSchemaProvider::NAMESPACE,
			);
			$values = is_array($result['values'] ?? null) ? $result['values'] : [];

			return true === ($values['allowLocalSendmail'] ?? false);
		} catch (\Throwable) {
			return false;
		}
	}

	public function shouldStoreMessageCopies(int $siteId): bool
	{
		$values = $this->forSite($siteId);
		if (array_key_exists('storeMessageCopies', $values)) {
			return (bool) $values['storeMessageCopies'];
		}

		$app = $this->forApplication();

		return array_key_exists('storeMessageCopies', $app) ? (bool) $app['storeMessageCopies'] : true;
	}

	public function shouldStoreSecurityEmailCopies(int $siteId): bool
	{
		$values = $this->forSite($siteId);
		if (array_key_exists('storeSecurityEmailCopies', $values)) {
			return true === $values['storeSecurityEmailCopies'];
		}

		$app = $this->forApplication();

		return true === ($app['storeSecurityEmailCopies'] ?? false);
	}

	public function getMessageCopyRetentionDays(int $siteId): int
	{
		$values = $this->forSite($siteId);
		$raw = $values['messageCopyRetentionDays'] ?? ($this->forApplication()['messageCopyRetentionDays'] ?? 14);
		$days = is_numeric($raw) ? (int) $raw : 14;

		return max(0, min(90, $days));
	}

	public function getMaxResendAttempts(int $siteId): int
	{
		$values = $this->forSite($siteId);
		$raw = $values['maxResendAttempts'] ?? ($this->forApplication()['maxResendAttempts'] ?? 3);
		$max = is_numeric($raw) ? (int) $raw : 3;

		return max(1, min(10, $max));
	}

	public function getMaxStoredCopyBytes(int $siteId): int
	{
		$values = $this->forSite($siteId);
		$raw = $values['maxStoredCopyBytes'] ?? ($this->forApplication()['maxStoredCopyBytes'] ?? 10_485_760);
		$bytes = is_numeric($raw) ? (int) $raw : 10_485_760;

		return max(1024, min(52_428_800, $bytes));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function forApplication(): array
	{
		try {
			$result = $this->settingsManager->read(
				SettingsScope::Application,
				0,
				CommunicationsSettingsSchemaProvider::NAMESPACE,
			);

			return is_array($result['values'] ?? null) ? $result['values'] : [];
		} catch (\Throwable) {
			return [];
		}
	}
}
