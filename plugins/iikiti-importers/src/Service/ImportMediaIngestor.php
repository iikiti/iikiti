<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Malware\MalwareDetectedException;
use iikiti\CMS\Malware\UploadMalwareScannerInterface;
use iikiti\CMS\Malware\UploadScanContext;
use iikiti\CMS\Malware\UploadScanDecision;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\Storage\AssetMimeTypeRegistry;
use iikiti\CMS\Storage\AssetStorageInterface;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Ingests media files from local staging archives or opt-in SSRF-safe HTTPS
 * URLs into the iikiti DAM with SHA-256 deduplication and maps source IDs in
 * `site_transfer_object_map`.
 */
final class ImportMediaIngestor
{
	private readonly NoPrivateNetworkHttpClient $httpClient;

	public function __construct(
		private readonly DigitalAssetManager $assetManager,
		private readonly AssetStorageInterface $storage,
		private readonly AssetMimeTypeRegistry $mimeRegistry,
		private readonly ImportUrlValidator $urlValidator,
		private readonly ImportSourceIdMapper $idMapper,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		HttpClientInterface $httpClient,
		private readonly ?UploadMalwareScannerInterface $malwareScanner = null,
	) {
		$this->httpClient = new NoPrivateNetworkHttpClient($httpClient);
	}

	/**
	 * @return array{assetId: int, title: string, mimeType: string, sourceRef: string}
	 */
	public function ingestFromLocalFile(
		string $localPath,
		string $originalName,
		string $title,
		Site $site,
		User $actor,
		string $sourceInstanceId,
		string $sourceId,
		string $sourceRef,
	): array {
		if (!is_file($localPath) || !is_readable($localPath)) {
			throw new \InvalidArgumentException(sprintf('Local media file "%s" does not exist or is unreadable.', $originalName));
		}

		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$detected = $finfo->file($localPath);
		$mimeType = strtolower(is_string($detected) && '' !== $detected ? $detected : 'application/octet-stream');
		if (!$this->mimeRegistry->isAllowed($mimeType)) {
			throw new \InvalidArgumentException(sprintf('Media MIME type "%s" is not permitted for upload.', $mimeType));
		}

		$size = filesize($localPath);
		$maxBytes = $this->mimeRegistry->maxBytesFor($mimeType);
		if (false === $size || $size < 1 || $size > $maxBytes) {
			throw new \InvalidArgumentException(sprintf('Media file "%s" is outside the allowed 1–%d byte range.', $originalName, $maxBytes));
		}

		// Copy into a temporary path so DigitalAssetManager never moves/deletes the archive source directly.
		$tempPath = $this->storage->createTemporaryPath($mimeType);
		if (!@copy($localPath, $tempPath)) {
			@unlink($tempPath);
			throw new \RuntimeException('Failed to stage local media file for DAM ingestion.');
		}

		try {
			return $this->finalizeUpload($tempPath, $originalName, $mimeType, $title, $site, $actor, $sourceInstanceId, $sourceId, $sourceRef);
		} finally {
			if (is_file($tempPath)) {
				@unlink($tempPath);
			}
		}
	}

	/**
	 * @return array{assetId: int, title: string, mimeType: string, sourceRef: string}
	 */
	public function ingestFromRemoteUrl(
		string $url,
		string $title,
		Site $site,
		User $actor,
		string $sourceInstanceId,
		string $sourceId,
		#[\SensitiveParameter]
		?string $authHeader = null,
	): array {
		$validatedUrl = $this->urlValidator->assertValid($url);
		$headers = [];
		if (null !== $authHeader && '' !== trim($authHeader)) {
			$headers['Authorization'] = $authHeader;
		}

		$response = $this->httpClient->request('GET', $validatedUrl, [
			'max_redirects' => 0,
			'timeout' => 15.0,
			'max_duration' => 30.0,
			'headers' => $headers,
		]);

		$statusCode = $response->getStatusCode();
		if (200 !== $statusCode) {
			throw new \RuntimeException(sprintf('Remote media download failed with HTTP %d.', $statusCode));
		}

		$respHeaders = $response->getHeaders(false);
		$declaredMime = strtolower(trim(explode(';', $respHeaders['content-type'][0] ?? 'application/octet-stream')[0]));
		if ('' === $declaredMime) {
			$declaredMime = 'application/octet-stream';
		}

		$hardCap = 20_971_520; // 20 MiB fallback ceiling before MIME sniffing
		if ($this->mimeRegistry->isAllowed($declaredMime)) {
			$hardCap = $this->mimeRegistry->maxBytesFor($declaredMime);
		}

		$declaredLength = isset($respHeaders['content-length'][0]) && is_numeric($respHeaders['content-length'][0]) ? (int) $respHeaders['content-length'][0] : null;
		if (null !== $declaredLength && ($declaredLength < 1 || $declaredLength > $hardCap)) {
			throw new \InvalidArgumentException(sprintf('Remote media exceeds the allowed 1–%d byte limit.', $hardCap));
		}

		$tempPath = $this->storage->createTemporaryPath($this->mimeRegistry->isAllowed($declaredMime) ? $declaredMime : 'application/octet-stream');
		$handle = @fopen($tempPath, 'wb');
		if (false === $handle) {
			@unlink($tempPath);
			throw new \RuntimeException('Unable to open temporary file for remote media download.');
		}

		try {
			$bytes = 0;
			$deadline = microtime(true) + 30.0;
			foreach ($this->httpClient->stream($response, 15.0) as $chunk) {
				if ($chunk->isTimeout() || microtime(true) > $deadline) {
					throw new \RuntimeException('Remote media download timed out.');
				}
				$content = $chunk->getContent();
				$bytes += strlen($content);
				if ($bytes > $hardCap) {
					throw new \InvalidArgumentException(sprintf('Remote media stream exceeded the %d byte limit.', $hardCap));
				}
				if ('' !== $content && strlen($content) !== fwrite($handle, $content)) {
					throw new \RuntimeException('Failed writing streamed remote media to temporary storage.');
				}
			}
			fflush($handle);
		} catch (\Throwable $e) {
			fclose($handle);
			@unlink($tempPath);
			throw $e;
		}
		fclose($handle);

		try {
			$finfo = new \finfo(FILEINFO_MIME_TYPE);
			$detected = $finfo->file($tempPath);
			$actualMime = strtolower(is_string($detected) && '' !== $detected ? $detected : 'application/octet-stream');
			if (!$this->mimeRegistry->isAllowed($actualMime)) {
				throw new \InvalidArgumentException(sprintf('Downloaded media MIME type "%s" is not permitted.', $actualMime));
			}
			$maxBytes = $this->mimeRegistry->maxBytesFor($actualMime);
			$actualSize = filesize($tempPath);
			if (false === $actualSize || $actualSize < 1 || $actualSize > $maxBytes) {
				throw new \InvalidArgumentException(sprintf('Downloaded media size is outside the allowed 1–%d byte range.', $maxBytes));
			}

			$uri = \Uri\Rfc3986\Uri::parse($validatedUrl);
			$pathPart = null !== $uri && '' !== $uri->getPath() ? $uri->getPath() : 'media';
			$base = basename($pathPart);
			$originalName = '' !== $base ? $base : 'media';

			return $this->finalizeUpload($tempPath, $originalName, $actualMime, $title, $site, $actor, $sourceInstanceId, $sourceId, $url);
		} finally {
			if (is_file($tempPath)) {
				@unlink($tempPath);
			}
		}
	}

	/**
	 * @return array{assetId: int, title: string, mimeType: string, sourceRef: string}
	 */
	private function finalizeUpload(
		string $tempPath,
		string $originalName,
		string $mimeType,
		string $title,
		Site $site,
		User $actor,
		string $sourceInstanceId,
		string $sourceId,
		string $sourceRef,
	): array {
		$baseTitle = pathinfo($originalName, PATHINFO_FILENAME);
		$safeTitle = '' !== trim($title) ? mb_substr(trim($title), 0, 255) : mb_substr('' !== $baseTitle ? $baseTitle : 'Imported media', 0, 255);
		// `$test = true` so UploadedFile::isValid() accepts non-HTTP-POST staged/downloaded files.
		$uploadedFile = new UploadedFile($tempPath, $originalName, $mimeType, null, true);

		if (null !== $this->malwareScanner && $this->malwareScanner->isActive()) {
			$verdict = $this->malwareScanner->scanUploadedFile(
				$uploadedFile,
				new UploadScanContext(
					targetType: 'import_media',
					targetId: $sourceId,
					siteId: (int) ($site->getId() ?? 0),
					originalFilename: $originalName,
					mimeType: $mimeType,
					sizeBytes: false !== $uploadedFile->getSize() ? (int) $uploadedFile->getSize() : null,
					timeoutSeconds: 5,
				),
			);
			if (UploadScanDecision::INFECTED === $verdict->decision) {
				throw new MalwareDetectedException($verdict->threatName ?? 'Malware.Detected', $verdict->severity ?? 'high');
			}
			if (UploadScanDecision::UNAVAILABLE === $verdict->decision) {
				throw new \RuntimeException('File security scanner is temporarily unavailable.');
			}
		}

		$asset = $this->assetManager->createUploadForSite(
			file: $uploadedFile,
			title: $safeTitle,
			visibility: 'public',
			site: $site,
			creator: $actor,
			duplicatePolicy: DigitalAssetManager::DUPLICATE_POLICY_REUSE,
		);

		$assetId = (int) ($asset->getId() ?? 0);
		if ($assetId <= 0) {
			throw new \RuntimeException('Ingested digital asset did not receive a persistent ID.');
		}

		$siteId = (int) ($site->getId() ?? 0);
		$numericSourceId = $this->idMapper->numericId('media', $sourceId);
		$this->storeMap($sourceInstanceId, (string) $siteId, UploadedDigitalAsset::class, $numericSourceId, (string) $siteId, $assetId);

		return [
			'assetId' => $assetId,
			'title' => $asset->getTitle(),
			'mimeType' => $asset->getMimeType(),
			'sourceRef' => $sourceRef,
		];
	}

	private function storeMap(
		string $instanceId,
		string $sourceSiteId,
		string $type,
		string $sourceId,
		string $destinationSiteId,
		int $destinationObjectId,
	): void {
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		$this->connection->executeStatement(
			$this->tableNames->qualifySql(
				'INSERT INTO site_transfer_object_map (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id, destination_object_id, created_at, updated_at) '.
				'VALUES (:instance, :sourceSite, :type, :sourceId, :destinationSite, :destinationId, :now, :now) '.
				'ON CONFLICT (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id) '.
				'DO UPDATE SET destination_object_id = EXCLUDED.destination_object_id, updated_at = EXCLUDED.updated_at',
			),
			[
				'instance' => $instanceId,
				'sourceSite' => $sourceSiteId,
				'type' => $type,
				'sourceId' => $sourceId,
				'destinationSite' => $destinationSiteId,
				'destinationId' => $destinationObjectId,
				'now' => $now,
			],
		);
	}
}
