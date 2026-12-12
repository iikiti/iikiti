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
}
