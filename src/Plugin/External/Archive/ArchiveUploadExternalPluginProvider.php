<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Archive;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\ExternalPluginSourceProviderInterface;
use iikiti\CMS\Plugin\External\Model\ExternalResolvedTarget;
use iikiti\CMS\Plugin\External\Model\ExternalSourceConfig;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\External\Model\ExternalTrackingMode;
use iikiti\CMS\Plugin\External\Model\ExternalUpdateInfo;
use iikiti\CMS\Plugin\External\Model\ExternalVersionPolicy;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginPackage;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;

/**
 * External plugin provider for custom-built `.zip` archives uploaded directly
 * by a global administrator.
 */
final readonly class ArchiveUploadExternalPluginProvider implements ExternalPluginSourceProviderInterface
{
	public const KEY = 'archive_upload';

	public function __construct(
		private StagedArchiveManager $stagedArchiveManager,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Direct ZIP Archive Upload';
	}

	#[\Override]
	public function supportsUpdateChecking(): bool
	{
		return false;
	}

	#[\Override]
	public function validateConfig(array $rawConfig): ExternalSourceConfig
	{
		$stagedUploadId = isset($rawConfig['stagedUploadId']) && is_string($rawConfig['stagedUploadId']) ? trim($rawConfig['stagedUploadId']) : '';
		if ('' === $stagedUploadId) {
			throw new PluginException('A stagedUploadId is required for archive uploads.');
		}

		$expectedSlug = isset($rawConfig['expectedSlug']) && is_string($rawConfig['expectedSlug']) && '' !== trim($rawConfig['expectedSlug']) ?
			trim($rawConfig['expectedSlug']) :
			null;
		$actorUserId = $rawConfig['actorUserId'] ?? null;
		if (null !== $actorUserId && !is_int($actorUserId) && !is_string($actorUserId)) {
			$actorUserId = null;
		}

		return new ExternalSourceConfig(
			provider: self::KEY,
			trackingMode: ExternalTrackingMode::Manual,
			versionPolicy: ExternalVersionPolicy::Pinned,
			stagedUploadId: $stagedUploadId,
			expectedSlug: $expectedSlug,
			actorUserId: $actorUserId,
		);
	}

	#[\Override]
	public function resolveTarget(
		ExternalSourceConfig $config,
		?string $currentVersion,
		?string $currentCommitSha,
		?string $requestedRef,
		?ExternalSourceCredentials $credentials,
	): ExternalResolvedTarget {
		if (null === $config->actorUserId) {
			throw new PluginException('An authenticated administrator identity is required to consume a staged upload.');
		}
		$staged = $this->stagedArchiveManager->getStaged((string) $config->stagedUploadId, $config->actorUserId);

		return new ExternalResolvedTarget(
			ref: $staged['originalFilename'],
			commitSha: $staged['checksum'],
		);
	}

	#[\Override]
	public function fetchPackage(
		ExternalSourceConfig $config,
		ExternalResolvedTarget $target,
		?ExternalSourceCredentials $credentials,
	): PluginPackage {
		if (null === $config->actorUserId) {
			throw new PluginException('An authenticated administrator identity is required to consume a staged upload.');
		}
		$staged = $this->stagedArchiveManager->copyForConsumption((string) $config->stagedUploadId, $config->actorUserId);
		$workingPath = $staged['workingPath'];

		$manifest = $this->readManifestFromZip($workingPath);
		if (null !== $config->expectedSlug && $manifest->slug !== $config->expectedSlug) {
			@unlink($workingPath);
			throw new PluginException(sprintf('Uploaded archive manifest slug "%s" does not match expected plugin slug "%s".', $manifest->slug, $config->expectedSlug));
		}

		return new PluginPackage(
			slug: $manifest->slug,
			version: $manifest->version,
			filePath: $workingPath,
			source: PluginSource::ExternalArchive,
			state: PluginState::UnverifiedExternal,
			checksum: $staged['checksum'],
			signature: null,
			signedBy: null,
			externalMetadata: [
				'provider' => self::KEY,
				'trackingMode' => ExternalTrackingMode::Manual->value,
				'installedRef' => $staged['originalFilename'],
			],
		);
	}

	#[\Override]
	public function checkForUpdate(
		ExternalSourceConfig $config,
		string $currentVersion,
		?string $currentCommitSha,
		?ExternalSourceCredentials $credentials,
	): ?ExternalUpdateInfo {
		return null;
	}

	private function readManifestFromZip(string $zipPath): PluginManifest
	{
		if (!class_exists(\ZipArchive::class)) {
			@unlink($zipPath);
			throw new PluginException('The zip extension is required to inspect plugin archives.');
		}

		$zip = new \ZipArchive();
		if (true !== $zip->open($zipPath)) {
			@unlink($zipPath);
			throw new PluginException('Could not open uploaded plugin archive.');
		}

		$stat = $zip->statName(PluginManifest::FILENAME);
		if (false === $stat || $stat['size'] > 1048576) {
			$zip->close();
			@unlink($zipPath);
			throw new PluginException(sprintf('Uploaded archive is missing root "%s" or it exceeds 1 MiB.', PluginManifest::FILENAME));
		}

		$contents = $zip->getFromName(PluginManifest::FILENAME, 1048576);
		$zip->close();

		if (false === $contents || '' === trim($contents)) {
			@unlink($zipPath);
			throw new PluginException(sprintf('Uploaded archive is missing root "%s".', PluginManifest::FILENAME));
		}

		try {
			$data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			@unlink($zipPath);
			throw new PluginException('Uploaded archive plugin.json is invalid JSON.', 0, $exception);
		}

		if (!is_array($data)) {
			@unlink($zipPath);
			throw new PluginException('Uploaded archive plugin.json must be a JSON object.');
		}

		return PluginManifest::fromArray($data);
	}
}
