<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Service;

use iikiti\CMS\Privacy\ErasureStrategy;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;

final readonly class PrivacyDsarSettings
{
	public const string NAMESPACE = 'privacy_dsar';
	public const string PLUGIN_SLUG = PrivacyDsarBundle::PLUGIN_SLUG;

	public function __construct(
		private SettingsManager $settingsManager,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(?int $siteId = null): array
	{
		try {
			$app = $this->settingsManager->read(SettingsScope::Application, 0, self::NAMESPACE) ?? [];
			if (null !== $siteId && $siteId > 0) {
				$site = $this->settingsManager->read(SettingsScope::Site, $siteId, self::NAMESPACE) ?? [];

				return array_merge($app, $site);
			}

			return $app;
		} catch (\Throwable) {
			return [];
		}
	}

	public function getDefaultErasureStrategy(?int $siteId = null): ErasureStrategy
	{
		$val = $this->all($siteId)['defaultErasureStrategy'] ?? 'anonymize';

		return 'delete' === $val ? ErasureStrategy::DELETE : ErasureStrategy::ANONYMIZE;
	}

	public function requiresApprovalForErasure(?int $siteId = null): bool
	{
		return (bool) ($this->all($siteId)['requireApprovalForErasure'] ?? true);
	}

	public function isPublicIntakeEnabled(?int $siteId = null): bool
	{
		return (bool) ($this->all($siteId)['publicIntakeEnabled'] ?? false);
	}

	public function isSelfServiceEnabled(?int $siteId = null): bool
	{
		return (bool) ($this->all($siteId)['selfServiceEnabled'] ?? true);
	}

	public function getSlaDays(?int $siteId = null): int
	{
		return max(1, min(90, (int) ($this->all($siteId)['slaDays'] ?? 30)));
	}

	public function getExportTtlDays(?int $siteId = null): int
	{
		return max(1, min(30, (int) ($this->all($siteId)['exportTtlDays'] ?? 7)));
	}

	public function getPublicExportTtlHours(?int $siteId = null): int
	{
		return max(1, min(168, (int) ($this->all($siteId)['publicExportTtlHours'] ?? 48)));
	}

	public function getMaxExportDownloads(?int $siteId = null): int
	{
		return max(1, min(20, (int) ($this->all($siteId)['maxExportDownloads'] ?? 5)));
	}

	public function getPublicMaxExportDownloads(?int $siteId = null): int
	{
		return max(1, min(5, (int) ($this->all($siteId)['publicMaxExportDownloads'] ?? 2)));
	}

	public function includeAttachmentsInExport(?int $siteId = null): bool
	{
		return (bool) ($this->all($siteId)['includeAttachmentsInExport'] ?? true);
	}

	public function getMaxExportZipBytes(?int $siteId = null): int
	{
		return max(1_048_576, min(268_435_456, (int) ($this->all($siteId)['maxExportZipBytes'] ?? 104_857_600)));
	}

	public function getVerificationTtlHours(?int $siteId = null): int
	{
		return max(1, min(72, (int) ($this->all($siteId)['verificationTtlHours'] ?? 24)));
	}

	public function getScrubRequestEmailAfterDays(?int $siteId = null): int
	{
		return max(0, min(365, (int) ($this->all($siteId)['scrubRequestEmailAfterDays'] ?? 30)));
	}

	public function isAutoRetentionScheduleEnabled(?int $siteId = null): bool
	{
		return (bool) ($this->all($siteId)['autoRetentionScheduleEnabled'] ?? false);
	}
}
