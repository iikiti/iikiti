<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Malware\MalwareDetectedException;
use iikiti\CMS\Malware\UploadMalwareScannerInterface;
use iikiti\CMS\Malware\UploadScanContext;
use iikiti\CMS\Malware\UploadScanDecision;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Validates, malware-scans (synchronously, fail-closed), and ingests directory submission
 * uploads as UploadedDigitalAsset rows inheriting iikiti-malware-scan quarantine guards.
 */
final readonly class DirectoryUploadHandler
{
	private const DEFAULT_MAX_FILES = 5;
	private const DEFAULT_MAX_BYTES = 5_242_880;
	private const DEFAULT_ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

	public function __construct(
		private UploadMalwareScannerInterface $malwareScanner,
		private DigitalAssetManager $digitalAssetManager,
		private UserRepository $users,
	) {
	}

	/**
	 * @return array{mediaIds:array<string,list<int>>,assets:list<AbstractDigitalAsset>,owner:?User}
	 */
	public function handleUploads(
		DirectorySubmissionProfile $profile,
		FileBag $files,
		Site $site,
		?User $actor,
		string $clientIp = '',
	): array {
		$flatFiles = $this->collectFiles($files);
		if ([] === $flatFiles) {
			return ['mediaIds' => [], 'assets' => [], 'owner' => null];
		}

		if (null === $actor && !$profile->isAnonymousUploadsEnabled()) {
			throw new AccessDeniedHttpException('File uploads require authentication for this directory submission profile.');
		}

		// Fail closed: never ingest untrusted directory uploads when malware scanning is inactive.
		if (!$this->malwareScanner->isActive()) {
			throw new ServiceUnavailableHttpException(null, 'File uploads are unavailable while malware scanning is inactive.');
		}

		$constraints = $profile->getUploadConstraints();
		$maxFiles = is_numeric($constraints['maxFiles'] ?? null) ? max(1, min(20, (int) $constraints['maxFiles'])) : self::DEFAULT_MAX_FILES;
		$maxBytes = is_numeric($constraints['maxBytesPerFile'] ?? null) ? max(1024, min(52_428_800, (int) $constraints['maxBytesPerFile'])) : self::DEFAULT_MAX_BYTES;
		$allowedMimes = is_array($constraints['allowedMimeTypes'] ?? null) && [] !== $constraints['allowedMimeTypes'] ?
			array_values(array_filter(
				array_map(static fn (mixed $m): string => is_string($m) ? strtolower(trim($m)) : '', $constraints['allowedMimeTypes']),
				static fn (string $m): bool => '' !== $m,
			)) :
			self::DEFAULT_ALLOWED_MIMES;

		if (count($flatFiles) > $maxFiles) {
			throw new UnprocessableEntityHttpException(sprintf('Too many uploaded files (maximum %d allowed).', $maxFiles));
		}

		$siteId = (int) ($site->getId() ?? 0);
		$validated = [];
		foreach ($flatFiles as $entry) {
			$file = $entry['file'];
			if (!$file->isValid()) {
				throw new UnprocessableEntityHttpException('One or more uploaded files could not be processed.');
			}
			$size = $file->getSize();
			if (false === $size || $size <= 0 || $size > $maxBytes) {
				throw new UnprocessableEntityHttpException(sprintf('Uploaded file exceeds maximum allowed size (%d bytes).', $maxBytes));
			}
			$detectedMime = strtolower($file->getMimeType() ?? '');
			if ('' === $detectedMime || !in_array($detectedMime, $allowedMimes, true)) {
				throw new UnprocessableEntityHttpException(sprintf('File type "%s" is not allowed for this directory.', $detectedMime));
			}

			$context = new UploadScanContext(
				targetType: 'directory_submission_upload',
				targetId: (string) ($profile->getId() ?? 0),
				siteId: $siteId,
				originalFilename: $file->getClientOriginalName(),
				mimeType: $detectedMime,
				sizeBytes: $size,
				actorId: null !== $actor && null !== $actor->getId() ? (int) $actor->getId() : null,
				timeoutSeconds: 4,
			);
			$verdict = $this->malwareScanner->scanUploadedFile($file, $context);
			if (UploadScanDecision::INFECTED === $verdict->decision) {
				throw new MalwareDetectedException('Uploaded file was rejected by malware scanning.');
			}
			if (UploadScanDecision::UNAVAILABLE === $verdict->decision) {
				throw new UnprocessableEntityHttpException('Malware scanning is temporarily unavailable; upload rejected.');
			}

			$validated[] = $entry;
		}

		$creator = $actor ?? $this->resolveSystemCreator();
		if (!$creator instanceof User) {
			throw new ServiceUnavailableHttpException(null, 'No dedicated ROLE_SYSTEM upload owner is configured for anonymous uploads.');
		}

		$mediaIds = [];
		$assets = [];
		try {
			foreach ($validated as $entry) {
				$file = $entry['file'];
				$title = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
				if ('' === trim($title)) {
					$title = 'Directory Upload';
				}
				$asset = $this->digitalAssetManager->createUploadForSite(
					file: $file,
					title: mb_substr(trim($title), 0, 200),
					visibility: 'private',
					site: $site,
					creator: $creator,
				);
				$assets[] = $asset;
				$assetId = $asset->getId();
				if (null !== $assetId) {
					$mediaIds[$entry['field']][] = (int) $assetId;
				}
			}
		} catch (\Throwable $e) {
			$this->cleanupAssets($assets, $creator);
			throw $e;
		}

		return ['mediaIds' => $mediaIds, 'assets' => $assets, 'owner' => $creator];
	}

	/**
	 * @param list<AbstractDigitalAsset> $assets
	 */
	public function cleanupAssets(array $assets, ?User $owner): void
	{
		if ([] === $assets || !$owner instanceof User) {
			return;
		}
		foreach ($assets as $asset) {
			try {
				$this->digitalAssetManager->delete($asset, $owner, force: true);
			} catch (\Throwable) {
				// Best-effort orphan cleanup during rollback.
			}
		}
	}

	/**
	 * @return list<array{field:string,file:UploadedFile}>
	 */
	private function collectFiles(FileBag $files): array
	{
		$collected = [];
		foreach ($files->all() as $fieldName => $item) {
			if ($item instanceof UploadedFile) {
				$collected[] = ['field' => (string) $fieldName, 'file' => $item];
			} elseif (is_array($item)) {
				foreach ($item as $sub) {
					if ($sub instanceof UploadedFile) {
						$collected[] = ['field' => (string) $fieldName, 'file' => $sub];
					}
				}
			}
		}

		return $collected;
	}

	private function resolveSystemCreator(): ?User
	{
		// Never assign untrusted anonymous uploads to the lowest-ID user / Super Admin.
		$candidates = $this->users->findBy([], ['id' => 'ASC'], 50);
		foreach ($candidates as $user) {
			if (in_array('ROLE_SYSTEM', $user->getRoles(), true) && !in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true)) {
				return $user;
			}
		}

		return null;
	}
}
