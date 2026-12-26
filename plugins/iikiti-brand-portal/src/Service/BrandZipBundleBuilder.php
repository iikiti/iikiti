<?php

declare(strict_types=1);

namespace iikiti\Extension\BrandPortal\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Storage\AssetStorageInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Builds bounded ZIP collection downloads using `ext-zip` (`ZipArchive`),
 * streaming entries via temp files (`addFile()`) instead of buffering up to
 * 250 MiB in PHP memory, and returning 404 when no assets can be bundled.
 */
final readonly class BrandZipBundleBuilder
{
	public const MAX_ASSETS = 50;
	public const MAX_TOTAL_BYTES = 262_144_000; // 250 MiB

	public function __construct(
		private AssetStorageInterface $storage,
	) {
	}

	/**
	 * @param list<AbstractDigitalAsset> $assets
	 */
	public function buildZipResponse(array $assets, string $bundleName = 'brand-assets'): Response
	{
		if (!class_exists(\ZipArchive::class)) {
			throw new \RuntimeException('PHP ext-zip is required for ZIP collection downloads.');
		}

		$tmpZipPath = tempnam(sys_get_temp_dir(), 'iikiti_bp_zip_');
		if (false === $tmpZipPath) {
			throw new \RuntimeException('Failed to create temporary ZIP file.');
		}

		$zip = new \ZipArchive();
		if (true !== $zip->open($tmpZipPath, \ZipArchive::OVERWRITE | \ZipArchive::CREATE)) {
			@unlink($tmpZipPath);
			throw new \RuntimeException('Failed to initialize ZIP archive.');
		}

		$totalBytes = 0;
		$usedNames = [];
		$count = 0;
		$tempEntryFiles = [];

		try {
			foreach ($assets as $asset) {
				if ($count >= self::MAX_ASSETS) {
					break;
				}
				$storageKey = $asset->getStorageKey();
				if (null === $storageKey || '' === $storageKey) {
					continue;
				}
				$declaredSize = (int) ($asset->getSize() ?? 0);
				if ($declaredSize > 0 && ($totalBytes + $declaredSize) > self::MAX_TOTAL_BYTES) {
					continue;
				}

				$tmpEntry = $this->copyStreamToTempFile($storageKey, self::MAX_TOTAL_BYTES - $totalBytes);
				if (null === $tmpEntry) {
					continue;
				}

				$entrySize = filesize($tmpEntry);
				if (false === $entrySize || ($totalBytes + $entrySize) > self::MAX_TOTAL_BYTES) {
					@unlink($tmpEntry);
					continue;
				}

				$tempEntryFiles[] = $tmpEntry;
				$entryName = $this->safeUniqueName($asset->getOriginalName() ?? ('asset-'.($asset->getId() ?? $count)), $usedNames);
				$zip->addFile($tmpEntry, $entryName);
				$totalBytes += $entrySize;
				++$count;
			}
		} finally {
			$zip->close();
			foreach ($tempEntryFiles as $f) {
				@unlink($f);
			}
		}

		if (0 === $count || !is_file($tmpZipPath)) {
			@unlink($tmpZipPath);

			return new Response('No downloadable assets available.', Response::HTTP_NOT_FOUND, [
				'Cache-Control' => 'private, no-store, max-age=0',
				'CDN-Cache-Control' => 'no-store',
				'X-Robots-Tag' => 'noindex, nofollow, noarchive',
				'Referrer-Policy' => 'no-referrer',
			]);
		}

		$safeSlug = trim((string) preg_replace('/[^a-zA-Z0-9._-]+/', '-', $bundleName), '-');
		if ('' === $safeSlug) {
			$safeSlug = 'brand-assets';
		}

		$response = new BinaryFileResponse($tmpZipPath);
		$response->deleteFileAfterSend(true);
		$response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $safeSlug.'.zip');
		$response->headers->set('Content-Type', 'application/zip');
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('CDN-Cache-Control', 'no-store');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$response->headers->set('Referrer-Policy', 'no-referrer');

		return $response;
	}

	/**
	 * @param array<string, int> $usedNames
	 */
	private function safeUniqueName(string $originalName, array &$usedNames): string
	{
		$base = basename(str_replace('\\', '/', $originalName));
		$base = (string) preg_replace('/[^a-zA-Z0-9._-]+/', '-', $base);
		if ('' === $base || '.' === $base || '..' === $base) {
			$base = 'asset';
		}

		$lower = strtolower($base);
		if (!isset($usedNames[$lower])) {
			$usedNames[$lower] = 1;

			return $base;
		}

		$n = ++$usedNames[$lower];
		$info = pathinfo($base);
		$ext = isset($info['extension']) && '' !== $info['extension'] ? '.'.$info['extension'] : '';

		return ('' !== $info['filename'] ? $info['filename'] : 'asset').'-'.$n.$ext;
	}

	private function copyStreamToTempFile(string $storageKey, int $maxBytes): ?string
	{
		if ($maxBytes <= 0) {
			return null;
		}
		try {
			$stream = $this->storage->readStream($storageKey);
		} catch (\Throwable) {
			return null;
		}
		if (!is_resource($stream)) {
			return null;
		}

		$tmp = tempnam(sys_get_temp_dir(), 'iikiti_bp_entry_');
		if (false === $tmp) {
			fclose($stream);

			return null;
		}

		$out = fopen($tmp, 'wb');
		if (false === $out) {
			fclose($stream);
			@unlink($tmp);

			return null;
		}

		try {
			$copied = stream_copy_to_stream($stream, $out, $maxBytes + 1);
			if (false === $copied || $copied > $maxBytes) {
				@unlink($tmp);

				return null;
			}
		} finally {
			fclose($out);
			fclose($stream);
		}

		return $tmp;
	}
}
