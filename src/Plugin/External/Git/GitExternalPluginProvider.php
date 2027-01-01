<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Git;

use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\External\ExternalPluginSourceProviderInterface;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalResolvedTarget;
use iikiti\CMS\Plugin\External\Model\ExternalSourceConfig;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\External\Model\ExternalTrackingMode;
use iikiti\CMS\Plugin\External\Model\ExternalUpdateInfo;
use iikiti\CMS\Plugin\External\Model\ExternalVersionPolicy;
use iikiti\CMS\Plugin\External\VersionPolicyEvaluator;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginPackage;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * External plugin provider backed by Git repositories (GitHub, GitLab,
 * Bitbucket, Gitea/Forgejo, or any generic Git host over HTTPS or SSH).
 */
final readonly class GitExternalPluginProvider implements ExternalPluginSourceProviderInterface
{
	public const KEY = 'git';

	private const MAX_FILES = 5000;
	private const MAX_UNCOMPRESSED_BYTES = 100 * 1024 * 1024;

	public function __construct(
		private GitUrlValidator $urlValidator,
		private GitRunnerInterface $gitRunner,
		private GitReleaseClient $releaseClient,
		private VersionPolicyEvaluator $versionEvaluator,
		#[Autowire('%kernel.project_dir%')]
		private string $projectDir,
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
		return 'Git Repository';
	}

	#[\Override]
	public function supportsUpdateChecking(): bool
	{
		return true;
	}

	#[\Override]
	public function validateConfig(array $rawConfig): ExternalSourceConfig
	{
		$repoUrl = isset($rawConfig['repoUrl']) && is_string($rawConfig['repoUrl']) ? trim($rawConfig['repoUrl']) : '';
		$parsed = $this->urlValidator->validateAndParse($repoUrl);

		$trackingModeValue = isset($rawConfig['trackingMode']) && is_string($rawConfig['trackingMode']) ? trim($rawConfig['trackingMode']) : ExternalTrackingMode::Tag->value;
		$trackingMode = ExternalTrackingMode::tryFrom($trackingModeValue);
		if (null === $trackingMode || ExternalTrackingMode::Manual === $trackingMode) {
			throw new PluginException(sprintf('Invalid Git tracking mode "%s". Expected "branch", "tag", or "release".', $trackingModeValue));
		}

		if (ExternalTrackingMode::Release === $trackingMode && !GitReleaseClient::supportsReleases($parsed['hostType'])) {
			throw new PluginException(sprintf('Host "%s" does not support release API tracking. Use "tag" or "branch" tracking mode instead.', $parsed['host']));
		}

		$policyValue = isset($rawConfig['versionPolicy']) && is_string($rawConfig['versionPolicy']) ? trim($rawConfig['versionPolicy']) : ExternalVersionPolicy::ExcludeMajor->value;
		$versionPolicy = ExternalVersionPolicy::tryFrom($policyValue) ?? throw new PluginException(sprintf('Invalid version policy "%s".', $policyValue));

		$authTypeValue = isset($rawConfig['authType']) && is_string($rawConfig['authType']) ? trim($rawConfig['authType']) : ExternalAuthType::None->value;
		$authType = ExternalAuthType::tryFrom($authTypeValue) ?? throw new PluginException(sprintf('Invalid authentication type "%s".', $authTypeValue));

		if (ExternalAuthType::None === $authType && $parsed['isSsh']) {
			throw new PluginException('SSH Git URLs require SSH deploy key authentication (authType: "ssh_key").');
		}
		if ($parsed['isSsh'] && ExternalAuthType::HttpsToken === $authType) {
			throw new PluginException('SSH Git URLs cannot use HTTPS token authentication. Use an SSH deploy key.');
		}
		if (!$parsed['isSsh'] && ExternalAuthType::SshKey === $authType) {
			throw new PluginException('HTTPS Git URLs cannot use SSH deploy key authentication. Use an HTTPS token or an SSH repository URL.');
		}

		$trackedRef = isset($rawConfig['trackedRef']) && is_string($rawConfig['trackedRef']) ? trim($rawConfig['trackedRef']) : null;
		if ('' === $trackedRef) {
			$trackedRef = null;
		}
		if (null !== $trackedRef && (str_starts_with($trackedRef, '-') || str_contains($trackedRef, '..') || 1 === preg_match('/[\x00-\x20\x7f]/', $trackedRef))) {
			throw new SecurityViolationException(sprintf('Invalid tracked ref "%s".', $trackedRef));
		}
		if (ExternalTrackingMode::Branch === $trackingMode && null === $trackedRef) {
			$trackedRef = 'main';
		}

		$subpath = $this->urlValidator->validateSubpath(
			isset($rawConfig['subpath']) && is_string($rawConfig['subpath']) ? $rawConfig['subpath'] : null,
		);
		$sshKnownHosts = isset($rawConfig['sshKnownHosts']) && is_string($rawConfig['sshKnownHosts']) && '' !== trim($rawConfig['sshKnownHosts']) ?
			trim($rawConfig['sshKnownHosts']) :
			null;
		$expectedSlug = isset($rawConfig['expectedSlug']) && is_string($rawConfig['expectedSlug']) && '' !== trim($rawConfig['expectedSlug']) ?
			trim($rawConfig['expectedSlug']) :
			null;

		return new ExternalSourceConfig(
			provider: self::KEY,
			trackingMode: $trackingMode,
			versionPolicy: $versionPolicy,
			allowPrerelease: (bool) ($rawConfig['allowPrerelease'] ?? false),
			repoUrl: $parsed['url'],
			gitHostType: $parsed['hostType'],
			subpath: $subpath,
			trackedRef: $trackedRef,
			authType: $authType,
			sshKnownHosts: $sshKnownHosts,
			expectedSlug: $expectedSlug,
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
		$parsed = $this->urlValidator->validateAndParse((string) $config->repoUrl);
		$httpOrigin = $parsed['isSsh'] ? null : $this->urlValidator->buildHttpOrigin($parsed);

		// Explicit ref requested by the caller (e.g. one-off tag/branch install or update).
		if (null !== $requestedRef && '' !== trim($requestedRef)) {
			$cleanRef = trim($requestedRef);
			if (str_starts_with($cleanRef, '-') || str_contains($cleanRef, '..') || 1 === preg_match('/[\x00-\x20\x7f]/', $cleanRef)) {
				throw new SecurityViolationException(sprintf('Invalid requested Git ref "%s".', $requestedRef));
			}

			return new ExternalResolvedTarget(ref: $cleanRef);
		}

		if (ExternalTrackingMode::Branch === $config->trackingMode) {
			$branch = $config->trackedRef ?? 'main';
			$remote = $this->gitRunner->lsRemote(
				$parsed['url'],
				$httpOrigin,
				heads: true,
				tags: false,
				pattern: 'refs/heads/'.$branch,
				credentials: $credentials,
				sshKnownHosts: $config->sshKnownHosts,
				resolvedIp: $parsed['resolvedIp'],
				expectedHost: $parsed['host'],
			);
			$sha = $remote['refs']['refs/heads/'.$branch] ?? null;
			if (null === $sha) {
				throw new PluginException(sprintf('Branch "%s" was not found in repository "%s".', $branch, $parsed['url']));
			}

			return new ExternalResolvedTarget(
				ref: $branch,
				commitSha: $sha,
				learnedSshKnownHosts: $remote['learnedKnownHosts'],
			);
		}

		if (ExternalTrackingMode::Release === $config->trackingMode) {
			$releases = $this->releaseClient->fetchReleases(
				$parsed['hostType'],
				$parsed['scheme'],
				$parsed['host'],
				$parsed['port'],
				$parsed['repoPath'],
				$config->allowPrerelease,
				$credentials,
			);
			$eval = $this->versionEvaluator->selectCandidate(
				$releases,
				$currentVersion,
				$config->versionPolicy,
				$config->allowPrerelease,
				$config->trackedRef,
			);
			if (null === $eval['selected']) {
				$message = null !== $eval['blockedMajorVersion'] ?
					sprintf('No eligible release found under policy "%s" (major version %s is available but excluded).', $config->versionPolicy->value, $eval['blockedMajorVersion']) :
					'No eligible release found in repository.';
				throw new PluginException($message);
			}

			return new ExternalResolvedTarget(
				ref: $eval['selected']['ref'],
				version: $eval['selected']['version'],
				releaseNotes: $eval['selected']['releaseNotes'],
				blockedMajorVersion: $eval['blockedMajorVersion'],
			);
		}

		// Tag tracking mode.
		$remote = $this->gitRunner->lsRemote(
			$parsed['url'],
			$httpOrigin,
			heads: false,
			tags: true,
			pattern: null,
			credentials: $credentials,
			sshKnownHosts: $config->sshKnownHosts,
			resolvedIp: $parsed['resolvedIp'],
			expectedHost: $parsed['host'],
		);
		$candidates = [];
		foreach (array_keys($remote['refs']) as $fullRef) {
			if (str_starts_with($fullRef, 'refs/tags/')) {
				$candidates[] = ['ref' => substr($fullRef, strlen('refs/tags/'))];
			}
		}

		$eval = $this->versionEvaluator->selectCandidate(
			$candidates,
			$currentVersion,
			$config->versionPolicy,
			$config->allowPrerelease,
			$config->trackedRef,
		);
		if (null === $eval['selected']) {
			$message = null !== $eval['blockedMajorVersion'] ?
				sprintf('No eligible tag found under policy "%s" (major version %s is available but excluded).', $config->versionPolicy->value, $eval['blockedMajorVersion']) :
				'No eligible SemVer tag found in repository.';
			throw new PluginException($message);
		}

		return new ExternalResolvedTarget(
			ref: $eval['selected']['ref'],
			version: $eval['selected']['version'],
			commitSha: $remote['refs']['refs/tags/'.$eval['selected']['ref']] ?? null,
			blockedMajorVersion: $eval['blockedMajorVersion'],
			learnedSshKnownHosts: $remote['learnedKnownHosts'],
		);
	}

	#[\Override]
	public function fetchPackage(
		ExternalSourceConfig $config,
		ExternalResolvedTarget $target,
		?ExternalSourceCredentials $credentials,
	): PluginPackage {
		$parsed = $this->urlValidator->validateAndParse((string) $config->repoUrl);
		$httpOrigin = $parsed['isSsh'] ? null : $this->urlValidator->buildHttpOrigin($parsed);

		$cacheDir = $this->projectDir.'/'.PluginLoader::CACHE_DIR;
		if (!is_dir($cacheDir) && !mkdir($cacheDir, 0o775, true) && !is_dir($cacheDir)) {
			throw new PluginException(sprintf('Could not create plugin cache directory "%s".', $cacheDir));
		}

		$cloneDir = $cacheDir.'/git-clone-'.bin2hex(random_bytes(8));
		try {
			$cloneResult = $this->gitRunner->shallowClone(
				$parsed['url'],
				$httpOrigin,
				$target->ref,
				$cloneDir,
				$credentials,
				$config->sshKnownHosts ?? $target->learnedSshKnownHosts,
				$parsed['resolvedIp'],
				$parsed['host'],
			);

			$pluginRoot = $cloneDir;
			if (null !== $config->subpath && '' !== $config->subpath) {
				$candidateRoot = realpath($cloneDir.'/'.$config->subpath);
				$realCloneRoot = realpath($cloneDir);
				if (false === $candidateRoot || false === $realCloneRoot || !is_dir($candidateRoot) || !str_starts_with($candidateRoot, $realCloneRoot.DIRECTORY_SEPARATOR)) {
					throw new SecurityViolationException(sprintf('Subpath "%s" does not resolve to a directory inside the cloned repository.', $config->subpath));
				}
				$pluginRoot = $candidateRoot;
			}

			$manifestPath = $pluginRoot.'/'.PluginManifest::FILENAME;
			if (!is_file($manifestPath)) {
				throw new PluginException(sprintf('Cloned repository does not contain "%s" at the expected path.', PluginManifest::FILENAME));
			}

			$manifest = PluginManifest::fromFile($manifestPath);
			if (null !== $config->expectedSlug && $manifest->slug !== $config->expectedSlug) {
				throw new PluginException(sprintf('Repository manifest slug "%s" does not match expected plugin slug "%s".', $manifest->slug, $config->expectedSlug));
			}

			$zipPath = $cacheDir.'/pkg-'.$manifest->slug.'-'.bin2hex(random_bytes(8)).'.zip';
			$this->zipDirectory($pluginRoot, $zipPath);

			$hash = hash_file('sha256', $zipPath);
			if (false === $hash) {
				@unlink($zipPath);
				throw new PluginException('Could not compute SHA-256 checksum for packaged Git plugin.');
			}

			$externalMetadata = [
				'provider' => self::KEY,
				'repoUrl' => $parsed['url'],
				'trackingMode' => $config->trackingMode->value,
				'trackedRef' => $config->trackedRef,
				'versionPolicy' => $config->versionPolicy->value,
				'installedRef' => $target->ref,
				'installedCommitSha' => $cloneResult['commitSha'],
			];
			$learnedHosts = $cloneResult['learnedKnownHosts'] ?? $target->learnedSshKnownHosts;
			if (null !== $learnedHosts) {
				$externalMetadata['learnedSshKnownHosts'] = $learnedHosts;
			}

			return new PluginPackage(
				slug: $manifest->slug,
				version: $manifest->version,
				filePath: $zipPath,
				source: PluginSource::ExternalGit,
				state: PluginState::UnverifiedExternal,
				checksum: 'sha256:'.strtolower($hash),
				signature: null,
				signedBy: null,
				externalMetadata: $externalMetadata,
			);
		} finally {
			$this->deleteDirectory($cloneDir);
		}
	}

	#[\Override]
	public function checkForUpdate(
		ExternalSourceConfig $config,
		string $currentVersion,
		?string $currentCommitSha,
		?ExternalSourceCredentials $credentials,
	): ExternalUpdateInfo {
		if (ExternalVersionPolicy::Pinned === $config->versionPolicy && ExternalTrackingMode::Branch !== $config->trackingMode) {
			return new ExternalUpdateInfo(updateAvailable: false);
		}

		$parsed = $this->urlValidator->validateAndParse((string) $config->repoUrl);
		$httpOrigin = $parsed['isSsh'] ? null : $this->urlValidator->buildHttpOrigin($parsed);

		if (ExternalTrackingMode::Branch === $config->trackingMode) {
			$branch = $config->trackedRef ?? 'main';
			$remote = $this->gitRunner->lsRemote(
				$parsed['url'],
				$httpOrigin,
				heads: true,
				tags: false,
				pattern: 'refs/heads/'.$branch,
				credentials: $credentials,
				sshKnownHosts: $config->sshKnownHosts,
				resolvedIp: $parsed['resolvedIp'],
				expectedHost: $parsed['host'],
			);
			$remoteSha = $remote['refs']['refs/heads/'.$branch] ?? null;
			if (null === $remoteSha || (null !== $currentCommitSha && strtolower($remoteSha) === strtolower($currentCommitSha))) {
				return new ExternalUpdateInfo(
					updateAvailable: false,
					learnedSshKnownHosts: $remote['learnedKnownHosts'],
				);
			}

			return new ExternalUpdateInfo(
				updateAvailable: true,
				availableVersion: null,
				availableRef: $branch,
				availableCommitSha: $remoteSha,
				learnedSshKnownHosts: $remote['learnedKnownHosts'],
			);
		}

		if (ExternalTrackingMode::Release === $config->trackingMode) {
			$releases = $this->releaseClient->fetchReleases(
				$parsed['hostType'],
				$parsed['scheme'],
				$parsed['host'],
				$parsed['port'],
				$parsed['repoPath'],
				$config->allowPrerelease,
				$credentials,
			);
			$eval = $this->versionEvaluator->selectCandidate(
				$releases,
				$currentVersion,
				$config->versionPolicy,
				$config->allowPrerelease,
				$config->trackedRef,
			);
			if (null === $eval['selected']) {
				return new ExternalUpdateInfo(
					updateAvailable: false,
					blockedMajorVersion: $eval['blockedMajorVersion'],
				);
			}

			return new ExternalUpdateInfo(
				updateAvailable: true,
				availableVersion: $eval['selected']['version'],
				availableRef: $eval['selected']['ref'],
				releaseNotes: $eval['selected']['releaseNotes'],
				blockedMajorVersion: $eval['blockedMajorVersion'],
			);
		}

		$remote = $this->gitRunner->lsRemote(
			$parsed['url'],
			$httpOrigin,
			heads: false,
			tags: true,
			pattern: null,
			credentials: $credentials,
			sshKnownHosts: $config->sshKnownHosts,
			resolvedIp: $parsed['resolvedIp'],
			expectedHost: $parsed['host'],
		);
		$candidates = [];
		foreach (array_keys($remote['refs']) as $fullRef) {
			if (str_starts_with($fullRef, 'refs/tags/')) {
				$candidates[] = ['ref' => substr($fullRef, strlen('refs/tags/'))];
			}
		}

		$eval = $this->versionEvaluator->selectCandidate(
			$candidates,
			$currentVersion,
			$config->versionPolicy,
			$config->allowPrerelease,
			$config->trackedRef,
		);
		if (null === $eval['selected']) {
			return new ExternalUpdateInfo(
				updateAvailable: false,
				blockedMajorVersion: $eval['blockedMajorVersion'],
				learnedSshKnownHosts: $remote['learnedKnownHosts'],
			);
		}

		return new ExternalUpdateInfo(
			updateAvailable: true,
			availableVersion: $eval['selected']['version'],
			availableRef: $eval['selected']['ref'],
			availableCommitSha: $remote['refs']['refs/tags/'.$eval['selected']['ref']] ?? null,
			blockedMajorVersion: $eval['blockedMajorVersion'],
			learnedSshKnownHosts: $remote['learnedKnownHosts'],
		);
	}

	private function zipDirectory(string $sourceDir, string $zipPath): void
	{
		if (!class_exists(\ZipArchive::class)) {
			throw new PluginException('The zip extension is required to package Git plugins.');
		}

		$zip = new \ZipArchive();
		if (true !== $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
			throw new PluginException(sprintf('Could not create package archive "%s".', $zipPath));
		}

		$realSource = realpath($sourceDir);
		if (false === $realSource) {
			$zip->close();
			@unlink($zipPath);
			throw new PluginException('Could not resolve cloned plugin directory.');
		}

		$fileCount = 0;
		$totalBytes = 0;
		$entries = [];

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($realSource, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);

		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			$relative = str_replace('\\', '/', $iterator->getSubPathname());
			if ('.git' === $relative || str_starts_with($relative, '.git/')) {
				continue;
			}
			// Never include symlinks from untrusted repositories.
			if ($item->isLink()) {
				continue;
			}
			if (!$item->isFile()) {
				continue;
			}

			++$fileCount;
			if ($fileCount > self::MAX_FILES) {
				$zip->close();
				@unlink($zipPath);
				throw new SecurityViolationException(sprintf('Repository plugin exceeds maximum file count (%d).', self::MAX_FILES));
			}

			$size = $item->getSize();
			if (false === $size || $size < 0 || ($totalBytes + $size) > self::MAX_UNCOMPRESSED_BYTES) {
				$zip->close();
				@unlink($zipPath);
				throw new SecurityViolationException('Repository plugin exceeds maximum uncompressed size limit.');
			}
			$totalBytes += $size;

			$entries[$relative] = $item->getPathname();
		}

		ksort($entries);
		foreach ($entries as $relative => $absolutePath) {
			if (!$zip->addFile($absolutePath, $relative)) {
				$zip->close();
				@unlink($zipPath);
				throw new PluginException(sprintf('Could not add "%s" to package archive.', $relative));
			}
			// Normalize timestamps, permissions, and compression so separate clones of
			// the same commit produce identical ZIP bytes and SHA-256 checksums.
			$zip->setMtimeName($relative, 315532800);
			$zip->setExternalAttributesName($relative, \ZipArchive::OPSYS_UNIX, 0o100644 << 16);
			$zip->setCompressionName($relative, \ZipArchive::CM_DEFLATE, 6);
		}

		$zip->close();
	}

	private function deleteDirectory(string $path): void
	{
		if (!is_dir($path)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isLink() || $item->isFile()) {
				@unlink($item->getPathname());
			} elseif ($item->isDir()) {
				@rmdir($item->getPathname());
			}
		}
		@rmdir($path);
	}
}
