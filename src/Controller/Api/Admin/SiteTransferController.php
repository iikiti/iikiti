<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchAccessPolicy;
use iikiti\CMS\Batch\CredentialRefreshRequired;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Batch\BatchJob;
use iikiti\CMS\Entity\Object\ExternalDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use iikiti\CMS\Transfer\SiteTransferExportService;
use iikiti\CMS\Transfer\SiteTransferImportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/site-transfer', name: 'api_admin_site_transfer_')]
final class SiteTransferController extends AppController
{
	#[Route('/sites', name: 'sites', methods: ['GET'])]
	public function sites(DigitalAssetAccessPolicy $access): JsonResponse
	{
		$user = $this->adminUser();
		if (null === $user) {
			return $this->forbidden();
		}
		$sites = $access->getManageableSites($user);

		return $this->json(['sites' => array_map(static function (Site $site): array {
			$properties = $site->getProperties();

			return ['id' => (string) $site->getId(), 'name' => $properties->get('name')?->getValue() ?? $properties->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? 'Site', 'domain' => $properties->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? ''];
		}, $sites), 'canCreateSite' => $this->isGranted('ROLE_SUPER_ADMIN') || $this->isGranted('ROLE_SYSTEM')]);
	}

	#[Route('/catalog', name: 'catalog', methods: ['GET'])]
	public function catalog(Request $request, SiteTransferCatalog $catalog, BatchAccessPolicy $access): JsonResponse
	{
		$user = $this->adminUser();
		$siteId = $request->query->get('siteId');
		if (null === $user || !is_scalar($siteId) || !$access->canManageSite($user, $siteId)) {
			return $this->forbidden();
		}

		return $this->json(['types' => $catalog->describe($siteId, $access->isGlobalAdmin($user))]);
	}

	#[Route('/exports', name: 'export_create', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function createExport(Request $request, SiteTransferExportService $exports, BatchAccessPolicy $access, ?LockFactory $lockFactory = null, ?AuditRecorder $auditRecorder = null): JsonResponse
	{
		$user = $this->adminUser();
		if (null === $user) {
			return $this->forbidden();
		}
		try {
			$data = $request->toArray();
			$siteId = $data['siteId'] ?? null;
			if (!is_scalar($siteId) || !$access->canManageSite($user, (string) $siteId)) {
				return $this->forbidden();
			}
			$types = $data['types'] ?? null;
			$properties = $data['properties'] ?? [];
			if (!is_array($types) || !is_array($properties)) {
				return $this->json(['error' => 'Types and property selection must be arrays.'], Response::HTTP_BAD_REQUEST);
			}
			$lock = $lockFactory?->createLock('site_transfer_export_'.(string) $siteId, 30.0);
			if (null !== $lock && !$lock->acquire(false)) {
				return $this->json(['error' => 'A site export is already being queued for this site.'], Response::HTTP_CONFLICT);
			}
			try {
				$selectedTypes = array_values(array_map('strval', $types));
				$job = $exports->create((string) $siteId, $selectedTypes, $properties, $user->getId() ?? throw new \LogicException('Admin user has no ID.'), $access->isGlobalAdmin($user));
			} finally {
				$lock?->release();
			}

			$auditRecorder?->record(
				sprintf('Created site export job #%s for site #%s', (string) $job->getId(), (string) $siteId),
				'site_export_created',
				'batch_job',
				$job->getId(),
				details: ['types' => $selectedTypes],
				siteId: (int) $siteId,
			);

			return $this->json(['jobId' => (string) $job->getId(), 'status' => $job->getStatus(), 'total' => $job->getTotalItems()], Response::HTTP_ACCEPTED);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
	}

	#[Route('/exports/{id}', name: 'export_info', requirements: ['id' => '\\d+'], methods: ['GET'])]
	public function exportInfo(int $id, EntityManagerInterface $entityManager, SiteTransferExportService $exports, SiteTransferCatalog $catalog, BatchAccessPolicy $access): JsonResponse
	{
		$user = $this->adminUser();
		$job = $entityManager->find(BatchJob::class, $id);
		if (null === $user || !$job instanceof BatchJob || !$access->canAccessJob($user, $job)) {
			return $this->notFound();
		}
		try {
			$header = $exports->getHeader($job);
		} catch (\InvalidArgumentException) {
			return $this->notFound();
		}
		if ($this->containsGlobalTable($header['types'] ?? [], $catalog) && !$access->isGlobalAdmin($user)) {
			return $this->forbidden();
		}

		return $this->json(['id' => (string) $job->getId(), 'status' => $job->getStatus(), 'manifest' => $header, 'manifestUrl' => sprintf('/api/admin/site-transfer/exports/%s/manifest', $job->getId())]);
	}

	#[Route('/exports/{id}/manifest', name: 'export_manifest', requirements: ['id' => '\\d+'], methods: ['GET'])]
	public function manifest(int $id, EntityManagerInterface $entityManager, SiteTransferExportService $exports, SiteTransferCatalog $catalog, BatchAccessPolicy $access, ?AuditRecorder $auditRecorder = null): Response
	{
		$user = $this->adminUser();
		$job = $entityManager->find(BatchJob::class, $id);
		if (null === $user || !$job instanceof BatchJob || !$access->canAccessJob($user, $job) || !in_array($job->getStatus(), [BatchJob::STATUS_COMPLETED, BatchJob::STATUS_COMPLETED_WITH_ERRORS], true)) {
			return $this->notFound();
		}
		try {
			$header = $exports->getHeader($job);
		} catch (\InvalidArgumentException) {
			return $this->notFound();
		}
		if ($this->containsGlobalTable($header['types'] ?? [], $catalog) && !$access->isGlobalAdmin($user)) {
			return $this->forbidden();
		}
		$path = $exports->getManifestPath($job);
		if (!is_file($path)) {
			return $this->notFound();
		}
		$sourceSiteId = $header['sourceSiteId'] ?? null;
		$auditRecorder?->record(
			sprintf('Downloaded site export manifest for job #%d', $id),
			'site_export_downloaded',
			'batch_job',
			$job->getId(),
			siteId: is_numeric($sourceSiteId) ? (int) $sourceSiteId : null,
		);
		$response = new BinaryFileResponse($path);
		$response->headers->set('Content-Type', 'application/x-ndjson; charset=utf-8');
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->setContentDisposition('attachment', sprintf('site-export-%s.ndjson', $id));

		return $response;
	}

	#[Route('/exports/{id}/assets/{assetId}', name: 'export_asset', requirements: ['id' => '\\d+', 'assetId' => '\\d+'], methods: ['GET'])]
	public function exportAsset(int $id, int $assetId, EntityManagerInterface $entityManager, DigitalAssetRepository $assets, DigitalAssetAccessPolicy $assetAccess, SiteTransferExportService $exports, BatchAccessPolicy $access, AssetStorageInterface $storage): Response
	{
		$user = $this->adminUser();
		$job = $entityManager->find(BatchJob::class, $id);
		if (null === $user || !$job instanceof BatchJob || !$access->canAccessJob($user, $job) || !in_array($job->getStatus(), [BatchJob::STATUS_COMPLETED, BatchJob::STATUS_COMPLETED_WITH_ERRORS], true)) {
			return $this->notFound();
		}
		try {
			$header = $exports->getHeader($job);
		} catch (\InvalidArgumentException) {
			return $this->notFound();
		}
		$asset = $assets->find($assetId);
		$site = $entityManager->find(Site::class, $header['sourceSiteId'] ?? 0);
		if (!$asset instanceof AbstractDigitalAsset || !$site instanceof Site || !in_array($asset::class, $header['types'] ?? [], true) || !$assetAccess->canManageAsset($user, $asset) || (!$asset->grantsAccessTo($site) && (string) $asset->getSiteId() !== (string) $site->getId())) {
			return $this->json(['error' => 'Asset is not available to this transfer user.'], Response::HTTP_FORBIDDEN);
		}
		if ($asset instanceof ExternalDigitalAsset) {
			$uri = $asset->getExternalUri();
			$parts = is_string($uri) ? parse_url($uri) : false;
			if (!is_array($parts) || 'https' !== strtolower($parts['scheme'] ?? '') || !isset($parts['host']) || '' === $parts['host'] || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
				return $this->json(['error' => 'External asset URL is invalid.'], Response::HTTP_NOT_FOUND);
			}
			$response = $this->redirect($uri, Response::HTTP_FOUND);
			$response->headers->set('Cache-Control', 'private, no-store');

			return $response;
		}
		$storageKey = $asset->getStorageKey();
		if (!$asset instanceof \iikiti\CMS\Entity\Object\UploadedDigitalAsset || null === $storageKey) {
			return $this->json(['error' => 'This asset has no locally downloadable binary.'], Response::HTTP_NOT_FOUND);
		}
		$filename = $asset->getOriginalName() ?? $asset->getTitle();
		if ($storage->isLocal()) {
			$path = $storage->pathFor($storageKey);
			if (!is_file($path)) {
				return $this->json(['error' => 'Asset binary is missing.'], Response::HTTP_NOT_FOUND);
			}
			$response = new BinaryFileResponse($path);
			$response->headers->set('Content-Type', $asset->getMimeType());
			$response->headers->set('X-Content-Type-Options', 'nosniff');
			$response->headers->set('Cache-Control', 'private, no-store');
			$response->setContentDisposition('attachment', $filename);

			return $response;
		}
		if (!$storage->exists($storageKey)) {
			return $this->json(['error' => 'Asset binary is missing.'], Response::HTTP_NOT_FOUND);
		}
		$response = new StreamedResponse(static function () use ($storage, $storageKey): void {
			$stream = $storage->readStream($storageKey);
			if (!is_resource($stream)) {
				throw new \RuntimeException('Asset binary stream could not be opened.');
			}
			try {
				while (!feof($stream)) {
					$chunk = fread($stream, 8192);
					if (false === $chunk || '' === $chunk) {
						break;
					}
					echo $chunk;
				}
			} finally {
				fclose($stream);
			}
		});
		$response->headers->set('Content-Type', $asset->getMimeType());
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $filename));
		$size = $storage->size($storageKey);
		if (null !== $size) {
			$response->headers->set('Content-Length', (string) $size);
		}

		return $response;
	}

	#[Route('/imports/preview', name: 'import_preview', methods: ['POST'])]
	public function previewImport(Request $request, SiteTransferImportService $imports, BatchAccessPolicy $access): JsonResponse
	{
		$user = $this->adminUser();
		if (null === $user) {
			return $this->forbidden();
		}
		try {
			$data = $request->toArray();

			return $this->json(['manifest' => $imports->preview((string) ($data['sourceUrl'] ?? ''), (string) ($data['exportId'] ?? ''), (string) ($data['sourceToken'] ?? ''), $access->isGlobalAdmin($user))]);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (CredentialRefreshRequired) {
			return $this->json(['error' => 'Source API token is expired or invalid.'], Response::HTTP_UNAUTHORIZED);
		} catch (\Throwable) {
			return $this->json(['error' => 'Unable to reach or validate the source export.'], Response::HTTP_BAD_GATEWAY);
		}
	}

	#[Route('/imports', name: 'import_create', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function createImport(Request $request, EntityManagerInterface $entityManager, SiteRepository $sites, SiteTransferImportService $imports, BatchAccessPolicy $access, ?LockFactory $lockFactory = null, ?AuditRecorder $auditRecorder = null): JsonResponse
	{
		$user = $this->adminUser();
		if (null === $user) {
			return $this->forbidden();
		}
		$newSite = false;
		$site = null;
		$lock = null;
		$lockAcquired = false;
		try {
			$data = $request->toArray();
			if (isset($data['targetSiteId'])) {
				if (!is_scalar($data['targetSiteId'])) {
					return $this->forbidden();
				}
				$site = $sites->find((string) $data['targetSiteId']);
				if (!$site instanceof Site || !$access->canManageSite($user, $site->getId())) {
					return $this->forbidden();
				}
				$lockTarget = (string) $site->getId();
			} else {
				if (!$access->isGlobalAdmin($user) || !is_array($data['newSite'] ?? null)) {
					return $this->forbidden();
				}
				$lockTarget = 'new';
			}

			$sourceUrl = (string) ($data['sourceUrl'] ?? '');
			$exportId = (string) ($data['exportId'] ?? '');
			$sourceToken = (string) ($data['sourceToken'] ?? '');
			// Perform the outbound metadata fetch before acquiring the DB advisory lock.
			$header = $imports->preview($sourceUrl, $exportId, $sourceToken);

			$lock = $lockFactory?->createLock('site_transfer_import_'.$lockTarget, 30.0);
			if (null !== $lock) {
				$lockAcquired = $lock->acquire(false);
				if (!$lockAcquired) {
					return $this->json(['error' => 'A site import is already being queued for this target site.'], Response::HTTP_CONFLICT);
				}
			}

			if (!$site instanceof Site) {
				$site = $this->createSite($data['newSite'], $user, $entityManager);
				$newSite = true;
			}
			$types = is_array($data['types'] ?? null) ? array_values($data['types']) : [];
			$properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];
			$job = $imports->create($sourceUrl, $exportId, $sourceToken, $header, $types, $properties, $site, $user->getId() ?? throw new \LogicException('Admin user has no ID.'), (int) ($data['maxAttempts'] ?? 3), $access->isGlobalAdmin($user));

			$auditRecorder?->record(
				sprintf('Started site import job #%s into site #%s', (string) $job->getId(), (string) $site->getId()),
				'site_import_started',
				'batch_job',
				$job->getId(),
				details: ['export_id' => $exportId, 'types' => $types, 'new_site' => $newSite],
				siteId: null !== $site->getId() ? (int) $site->getId() : null,
			);

			return $this->json(['jobId' => (string) $job->getId(), 'status' => $job->getStatus(), 'total' => $job->getTotalItems(), 'destinationSiteId' => (string) $site->getId()], Response::HTTP_ACCEPTED);
		} catch (\InvalidArgumentException $exception) {
			if ($newSite && $site instanceof Site) {
				$entityManager->remove($site);
				$entityManager->flush();
			}

			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (CredentialRefreshRequired) {
			if ($newSite && $site instanceof Site) {
				$storedSite = $entityManager->find(Site::class, $site->getId());
				if ($storedSite instanceof Site) {
					$entityManager->remove($storedSite);
					$entityManager->flush();
				}
			}

			return $this->json(['error' => 'Source API token is expired or invalid.'], Response::HTTP_UNAUTHORIZED);
		} catch (\Throwable) {
			if ($newSite && $site instanceof Site) {
				$storedSite = $entityManager->find(Site::class, $site->getId());
				if ($storedSite instanceof Site) {
					$entityManager->remove($storedSite);
					$entityManager->flush();
				}
			}

			return $this->json(['error' => 'Unable to create the site import job.'], Response::HTTP_BAD_GATEWAY);
		} finally {
			if ($lockAcquired && null !== $lock) {
				$lock->release();
			}
		}
	}

	#[Route('/imports/{id}/credentials', name: 'import_credentials', requirements: ['id' => '\\d+'], methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function refreshImportCredentials(int $id, Request $request, EntityManagerInterface $entityManager, BatchAccessPolicy $access, SiteTransferImportService $imports, ?LockFactory $lockFactory = null, ?SiteTransferCatalog $catalog = null, ?AuditRecorder $auditRecorder = null): JsonResponse
	{
		$user = $this->adminUser();
		$job = $entityManager->find(BatchJob::class, $id);
		if (null === $user || !$job instanceof BatchJob || !$access->canAccessJob($user, $job) || BatchJob::STATUS_PAUSED !== $job->getStatus()) {
			return $this->notFound();
		}
		$importTypes = $job->getConfiguration()['siteTransferImport']['types'] ?? [];
		if (null !== $catalog && $this->containsGlobalTable(is_array($importTypes) ? $importTypes : [], $catalog) && !$access->isGlobalAdmin($user)) {
			return $this->forbidden();
		}
		$lock = $lockFactory?->createLock('site_transfer_import_credentials_'.$id, 30.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				return $this->json(['error' => 'Credential refresh is already in progress for this import job.'], Response::HTTP_CONFLICT);
			}
		}
		try {
			$token = (string) ($request->toArray()['sourceToken'] ?? '');
			if (!$imports->refreshCredentials($id, $token)) {
				return $this->json(['error' => 'Import job cannot be resumed.'], Response::HTTP_CONFLICT);
			}

			$auditRecorder?->record(
				sprintf('Refreshed credentials for site import job #%d', $id),
				'site_import_creds_refreshed',
				'batch_job',
				$job->getId(),
				siteId: null !== $job->getSiteId() ? (int) $job->getSiteId() : null,
			);

			return $this->json(['resumed' => true]);
		} catch (\Throwable) {
			return $this->json(['error' => 'Source credentials were rejected.'], Response::HTTP_UNAUTHORIZED);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}
	}

	/** @param array<string,mixed> $data */
	private function createSite(array $data, User $user, EntityManagerInterface $entityManager): Site
	{
		$name = trim((string) ($data['name'] ?? ''));
		$domain = strtolower(trim((string) ($data['domain'] ?? '')));
		if ('' === $name || mb_strlen($name) > 255 || '' === $domain || str_contains($domain, '/') || str_contains($domain, '@') || false === filter_var('https://'.$domain, FILTER_VALIDATE_URL)) {
			throw new \InvalidArgumentException('New destination site requires a valid name and domain.');
		}
		$site = new Site();
		$site->setProperties(new ArrayCollection());
		$site->setSiteId(0);
		$site->setCreatorId($user->getId() ?? throw new \LogicException('Admin user has no ID.'));
		$site->setCreatedDate(new \DateTimeImmutable());
		$site->setProperty('name', $name);
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $domain);
		$entityManager->persist($site);
		$entityManager->flush();

		return $site;
	}

	/** @param array<mixed> $types */
	private function containsGlobalTable(array $types, SiteTransferCatalog $catalog): bool
	{
		foreach ($types as $type) {
			if (is_string($type) && $catalog->isGlobalTableType($type)) {
				return true;
			}
		}

		return false;
	}

	private function adminUser(): ?User
	{
		$user = $this->getUser();

		return $user instanceof User && $this->isGranted('ROLE_ADMIN') ? $user : null;
	}

	private function forbidden(): JsonResponse
	{
		return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
	}

	private function notFound(): JsonResponse
	{
		return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
	}
}
