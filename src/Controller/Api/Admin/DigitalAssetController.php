<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditManager;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRecipeValidator;
use iikiti\CMS\DigitalAsset\PerceptualHash\PerceptualDuplicateFinder;
use iikiti\CMS\DigitalAsset\PerceptualHash\PerceptualHashEncoder;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\DigitalAsset\Usage\AssetUsageIndexInterface;
use iikiti\CMS\DigitalAsset\Usage\AssetUsageReference;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\DigitalAssetVersion;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Exception\AssetInUseException;
use iikiti\CMS\Exception\DigitalAssetPublishBlockedException;
use iikiti\CMS\Exception\DuplicateAssetException;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetFilterCriteria;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\DigitalAssetVersionRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\AssetSignedUrlService;
use iikiti\CMS\Service\AssetStreamResponseFactory;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Service\DigitalAssetBulkActionService;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\Service\DigitalAssetSerializer;
use iikiti\CMS\Service\DigitalAssetVersionManager;
use iikiti\CMS\Value\LocaleTag;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/assets', name: 'api_admin_digital_assets_')]
final class DigitalAssetController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		#[Autowire('%asset_expiry_warning_days%')]
		private readonly int $expiryWarningDays = 14,
		/** @var iterable<DigitalAssetDeliveryGuardInterface> */
		#[AutowireIterator('iikiti.digital_asset_delivery_guard')]
		private readonly iterable $deliveryGuards = [],
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'index', methods: ['GET'])]
	public function index(
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetSerializer $serializer,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		try {
			$requestedLocale = $this->requestedLocale($request);
			$criteria = DigitalAssetFilterCriteria::fromRequest($request, 25, 100);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$isGlobalAdmin = $accessPolicy->isGlobalAdmin($user);
		$manageableSiteIds = $isGlobalAdmin ? [] : $accessPolicy->getManageableSiteIds($user);

		$records = $assets->findManageableFiltered($manageableSiteIds, $isGlobalAdmin, $criteria);
		$totalItems = $assets->countManageableFiltered($manageableSiteIds, $isGlobalAdmin, $criteria);
		$facets = $assets->computeFacets($manageableSiteIds, $isGlobalAdmin, $criteria);
		$page = (int) floor($criteria->offset / $criteria->limit) + 1;

		return $this->json([
			'assets' => $serializer->serializeMany($records, $requestedLocale, true),
			'totalItems' => $totalItems,
			'page' => $page,
			'itemsPerPage' => $criteria->limit,
			'facets' => $facets,
		]);
	}

	#[Route('/bulk', name: 'bulk', methods: ['POST'])]
	public function bulk(
		Request $request,
		DigitalAssetBulkActionService $bulkActions,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}

		$payload = $this->payload($request);
		$action = isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : '';
		$assetIds = $payload['assetIds'] ?? null;
		if (!is_array($assetIds)) {
			return $this->json(['error' => 'assetIds must be a list of asset IDs.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$params = isset($payload['params']) && is_array($payload['params']) ? $payload['params'] : [];
		foreach (['folderId', 'tagIds', 'tagNames', 'namespace', 'collectionId', 'visibility', 'siteIds', 'force'] as $key) {
			if (!array_key_exists($key, $params) && array_key_exists($key, $payload)) {
				$params[$key] = $payload[$key];
			}
		}

		try {
			$result = $bulkActions->execute($action, array_values($assetIds), $params, $user);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		return $this->json($result);
	}

	#[Route('/sites', name: 'sites', methods: ['GET'])]
	public function sites(
		DigitalAssetAccessPolicy $accessPolicy,
		SiteRegistry $siteRegistry,
		?SiteRepository $siteRepository = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$records = $accessPolicy->getManageableSites($user);
		$currentSite = $siteRegistry::getCurrent();
		$currentLocales = $this->resolveSiteLocales($currentSite, $siteRepository);

		return $this->json([
			'sites' => array_map(function (Site $site) use ($siteRepository): array {
				$properties = $site->getProperties();
				$locales = $this->resolveSiteLocales($site, $siteRepository);

				return [
					'id' => $site->getId(),
					'domain' => $properties->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? '',
					'name' => $properties->get('name')?->getValue() ?? $properties->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? 'Site',
					'defaultLocale' => $locales['defaultLocale'],
					'supportedContentLocales' => $locales['supportedContentLocales'],
				];
			}, $records),
			'defaultSiteId' => $currentSite->getId(),
			'defaultLocale' => $currentLocales['defaultLocale'],
			'supportedContentLocales' => $currentLocales['supportedContentLocales'],
			'expiryWarningDays' => max(1, $this->expiryWarningDays),
		]);
	}

	#[Route('/check-duplicate', name: 'check_duplicate', methods: ['POST'])]
	public function checkDuplicate(
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetSerializer $serializer,
		?PerceptualDuplicateFinder $perceptualDuplicates = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}

		$payload = $this->payload($request);
		$checksum = isset($payload['checksum']) && is_string($payload['checksum']) ?
			strtolower(trim($payload['checksum'])) :
			'';
		$rawDhash = isset($payload['dhash']) && is_string($payload['dhash']) ? strtolower(trim($payload['dhash'])) : null;
		$rawPhash = isset($payload['phash']) && is_string($payload['phash']) ? strtolower(trim($payload['phash'])) : null;
		$hasDhash = null !== $rawDhash && '' !== $rawDhash;
		$hasPhash = null !== $rawPhash && '' !== $rawPhash;

		if (1 !== preg_match('/^[a-f0-9]{64}$/', $checksum) && !$hasDhash && !$hasPhash) {
			return $this->json(['error' => 'checksum must be a valid 64-character SHA-256 hex digest (or provide dhash/phash).'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if ($hasDhash && !PerceptualHashEncoder::isValidHexHash($rawDhash)) {
			return $this->json(['error' => 'dhash must be a valid 16-character hexadecimal string.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if ($hasPhash && !PerceptualHashEncoder::isValidHexHash($rawPhash)) {
			return $this->json(['error' => 'phash must be a valid 16-character hexadecimal string.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$requestedSiteIds = array_map(
				static fn (mixed $id): string => trim((string) $id),
				$this->siteIds($payload['siteIds'] ?? []),
			);
			$requestedSiteIds = array_values(array_unique(array_filter(
				$requestedSiteIds,
				static fn (string $id): bool => '' !== $id && ctype_digit($id),
			)));
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$isGlobalAdmin = $accessPolicy->isGlobalAdmin($user);
		if ($isGlobalAdmin) {
			$scopeSiteIds = $requestedSiteIds;
		} else {
			$manageableSiteIds = array_map(
				static fn (int|string $id): string => (string) $id,
				$accessPolicy->getManageableSiteIds($user),
			);
			$scopeSiteIds = [] !== $requestedSiteIds ?
				array_values(array_intersect($requestedSiteIds, $manageableSiteIds)) :
				$manageableSiteIds;
		}

		$matches = [];
		if (1 === preg_match('/^[a-f0-9]{64}$/', $checksum)) {
			$matches = $assets->findByChecksumForSites($checksum, $scopeSiteIds, $isGlobalAdmin);
			if (!$isGlobalAdmin) {
				$matches = array_values(array_filter(
					$matches,
					static fn (AbstractDigitalAsset $match): bool => $accessPolicy->canManageAsset($user, $match),
				));
			}
		}

		$maxDistance = isset($payload['maxDistance']) && (is_int($payload['maxDistance']) || (is_string($payload['maxDistance']) && ctype_digit($payload['maxDistance']))) ?
			(int) $payload['maxDistance'] :
			null;
		$nearMatches = [];
		if (($hasDhash || $hasPhash) && null !== $perceptualDuplicates) {
			$exactIds = array_map(static fn (AbstractDigitalAsset $a): string => (string) $a->getId(), $matches);
			$candidates = $perceptualDuplicates->findMatches(
				$hasDhash ? $rawDhash : null,
				$hasPhash ? $rawPhash : null,
				$scopeSiteIds,
				$isGlobalAdmin,
				$maxDistance,
				null,
				10,
				!$isGlobalAdmin,
			);
			$nearMatches = array_values(array_filter(
				$candidates,
				static fn (array $entry): bool => !in_array((string) ($entry['asset']['id'] ?? ''), $exactIds, true),
			));
		}

		$response = $this->json([
			'duplicate' => [] !== $matches,
			'matches' => $serializer->serializeMany($matches, null, false),
			'nearDuplicate' => [] !== $nearMatches,
			'nearMatches' => $nearMatches,
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/upload', name: 'upload', methods: ['POST'])]
	public function upload(
		Request $request,
		DigitalAssetManager $manager,
		DigitalAssetSerializer $serializer,
		DigitalAssetAccessPolicy $accessPolicy,
		?PerceptualDuplicateFinder $perceptualDuplicates = null,
	): JsonResponse {
		if (!$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$user = $this->getUser();
		$file = $request->files->get('file');
		if (!$user instanceof User || !$file instanceof UploadedFile) {
			return $this->json(['error' => 'An authenticated admin and uploaded file are required.'], Response::HTTP_BAD_REQUEST);
		}
		try {
			$rawFolderId = $request->request->get('folderId');
			$folderId = is_string($rawFolderId) && '' !== trim($rawFolderId) ? trim($rawFolderId) : null;
			$duplicatePolicy = strtolower(trim((string) $request->request->get('duplicatePolicy', DigitalAssetManager::DUPLICATE_POLICY_ALLOW)));
			if ('' === $duplicatePolicy) {
				$duplicatePolicy = DigitalAssetManager::DUPLICATE_POLICY_ALLOW;
			}
			$license = null;
			$rawLicense = $request->request->get('license');
			if (is_string($rawLicense) && '' !== trim($rawLicense)) {
				$decodedLicense = json_decode($rawLicense, true);
				if (!is_array($decodedLicense)) {
					throw new \InvalidArgumentException('license must be a valid JSON object.');
				}
				$license = $decodedLicense;
			}
			$requestParams = $request->request->all();
			$asset = $manager->createUpload(
				$file,
				(string) $request->request->get('title', ''),
				(string) $request->request->get('visibility', 'private'),
				$this->siteIds($requestParams['siteIds'] ?? ''),
				$user,
				$folderId,
				$this->idList($requestParams['tagIds'] ?? '', 'tagIds'),
				$duplicatePolicy,
				$license,
			);
		} catch (DuplicateAssetException $exception) {
			return $this->json([
				'error' => $exception->getMessage(),
				'duplicate' => true,
				'matches' => $serializer->serializeMany($exception->getMatches(), null, false),
			], Response::HTTP_CONFLICT);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		if (DigitalAssetManager::DUPLICATE_POLICY_REUSE === $duplicatePolicy) {
			$payload = $serializer->serialize($asset, null, true, null, null);
		} else {
			$payload = $serializer->serialize($asset, null, false, [], 0);
			$payload['workflowInstances'] = [];
		}

		if (null !== $perceptualDuplicates && (null !== $asset->getDhash() || null !== $asset->getPhash())) {
			$isGlobalAdmin = $accessPolicy->isGlobalAdmin($user);
			$scopeSiteIds = $isGlobalAdmin ? [] : $accessPolicy->getManageableSiteIds($user);
			$payload['nearDuplicates'] = $perceptualDuplicates->findSimilarToAsset(
				$asset,
				$scopeSiteIds,
				$isGlobalAdmin,
				null,
				5,
				!$isGlobalAdmin,
			);
		} else {
			$payload['nearDuplicates'] = [];
		}

		return $this->json($payload, Response::HTTP_CREATED);
	}

	#[Route('/uri', name: 'create_uri', methods: ['POST'])]
	public function createUri(
		Request $request,
		DigitalAssetManager $manager,
		DigitalAssetSerializer $serializer,
	): JsonResponse {
		if (!$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->forbidden();
		}
		$payload = $this->payload($request);
		try {
			$folderId = null;
			if (isset($payload['folderId']) && (is_int($payload['folderId']) || is_string($payload['folderId']))) {
				$folderId = $payload['folderId'];
			}
			$license = isset($payload['license']) && is_array($payload['license']) ? $payload['license'] : null;
			$asset = $manager->createExternal(
				(string) ($payload['uri'] ?? ''),
				(string) ($payload['title'] ?? ''),
				(string) ($payload['visibility'] ?? 'private'),
				$this->siteIds($payload['siteIds'] ?? []),
				$user,
				isset($payload['mimeType']) ? (string) $payload['mimeType'] : null,
				$folderId,
				$this->idList($payload['tagIds'] ?? [], 'tagIds'),
				$license,
			);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		$serialized = $serializer->serialize($asset, null, false, [], 0);
		$serialized['workflowInstances'] = [];

		return $this->json($serialized, Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\\d+'])]
	public function show(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetSerializer $serializer,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		try {
			$requestedLocale = $this->requestedLocale($request);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->json($serializer->serialize($asset, $requestedLocale, true));
	}

	#[Route('/{id}', name: 'update', methods: ['PUT'], requirements: ['id' => '\\d+'])]
	public function update(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetManager $manager,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetSerializer $serializer,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		try {
			$requestedLocale = $this->requestedLocale($request);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		try {
			$asset = $manager->update($asset, $this->payload($request), $user);
		} catch (DigitalAssetPublishBlockedException $exception) {
			return $this->json([
				'error' => $exception->getMessage(),
				'reason' => $exception->getReason(),
				'details' => $exception->getDetails(),
			], Response::HTTP_CONFLICT);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		return $this->json($serializer->serialize($asset, $requestedLocale, true));
	}

	#[Route('/{id}', name: 'delete', methods: ['DELETE'], requirements: ['id' => '\\d+'])]
	public function delete(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetManager $manager,
		DigitalAssetAccessPolicy $accessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$force = $this->parseBool($request->query->get('force', false));
		try {
			$manager->delete($asset, $user, $force);
		} catch (AssetInUseException $exception) {
			return $this->json([
				'error' => $exception->getMessage(),
				'usageCount' => $exception->getUsageCount(),
				'usages' => $exception->getUsages(),
			], Response::HTTP_CONFLICT);
		}

		return $this->json(['deleted' => true]);
	}

	#[Route('/{id}/usage', name: 'usage', methods: ['GET'], requirements: ['id' => '\\d+'])]
	public function usage(
		int $id,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		AssetUsageIndexInterface $usageIndex,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$references = $usageIndex->findUsage($id);

		return $this->json([
			'assetId' => $id,
			'usageCount' => count($references),
			'usages' => array_map(static fn (AssetUsageReference $ref): array => $ref->toArray(), $references),
		]);
	}

	#[Route('/{id}/versions', name: 'versions', methods: ['GET'], requirements: ['id' => '\\d+'])]
	public function versions(
		int $id,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetVersionManager $versionManager,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->json([
			'currentVersion' => $asset->getCurrentVersion(),
			'versions' => $versionManager->listVersions($asset),
		]);
	}

	#[Route('/{id}/replace', name: 'replace', methods: ['POST'], requirements: ['id' => '\\d+'])]
	#[IsGranted('ROLE_ADMIN')]
	public function replace(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetVersionManager $versionManager,
		DigitalAssetSerializer $serializer,
		?LockFactory $lockFactory = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded assets can be replaced in place.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$file = $request->files->get('file');
		if (!$file instanceof UploadedFile) {
			return $this->json(['error' => 'A replacement file is required.'], Response::HTTP_BAD_REQUEST);
		}

		$rawChangeNote = $request->request->get('changeNote');
		$changeNote = is_string($rawChangeNote) && '' !== trim($rawChangeNote) ? trim($rawChangeNote) : null;
		$allowMimeChange = $this->parseBool($request->request->get('allowMimeChange', false));

		$lock = $lockFactory?->createLock('digital_asset_mutate_'.$id, 30.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				return $this->json(['error' => 'Another version operation is already in progress for this asset.'], Response::HTTP_CONFLICT);
			}
		}

		try {
			$result = $versionManager->replace($asset, $file, $user, $changeNote, $allowMimeChange);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}

		$serializedAsset = $serializer->serialize($result['asset'], null, true, null);
		$serializedVersion = $versionManager->serializeVersion($result['version'], $result['asset']);

		return $this->json(array_merge($serializedAsset, [
			'asset' => $serializedAsset,
			'version' => $serializedVersion,
		]));
	}

	#[Route('/{id}/versions/{versionNumber}/rollback', name: 'version_rollback', methods: ['POST'], requirements: ['id' => '\\d+', 'versionNumber' => '\\d+'])]
	#[IsGranted('ROLE_ADMIN')]
	public function rollbackVersion(
		int $id,
		int $versionNumber,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetVersionManager $versionManager,
		DigitalAssetSerializer $serializer,
		?LockFactory $lockFactory = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded assets support version rollback.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$payload = $this->payload($request);
		$changeNote = isset($payload['changeNote']) && is_string($payload['changeNote']) && '' !== trim($payload['changeNote']) ?
			trim($payload['changeNote']) :
			null;

		$lock = $lockFactory?->createLock('digital_asset_mutate_'.$id, 30.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				return $this->json(['error' => 'Another version operation is already in progress for this asset.'], Response::HTTP_CONFLICT);
			}
		}

		try {
			$result = $versionManager->rollback($asset, $versionNumber, $user, $changeNote);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\RuntimeException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}

		$serializedAsset = $serializer->serialize($result['asset'], null, true, null);
		$serializedVersion = $versionManager->serializeVersion($result['version'], $result['asset']);

		return $this->json(array_merge($serializedAsset, [
			'asset' => $serializedAsset,
			'version' => $serializedVersion,
		]));
	}

	#[Route('/{id}/versions/{versionNumber}/download', name: 'version_download', methods: ['GET'], requirements: ['id' => '\\d+', 'versionNumber' => '\\d+'])]
	public function downloadVersion(
		int $id,
		int $versionNumber,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetVersionManager $versionManager,
		AssetStreamResponseFactory $responseFactory,
		?AuditRecorder $auditRecorder = null,
	): Response {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded assets have downloadable versions.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$version = $versionManager->findVersion($asset, $versionNumber);
		if (!$version instanceof DigitalAssetVersion) {
			return $this->json(['error' => 'Asset version not found.'], Response::HTTP_NOT_FOUND);
		}

		$overrideRequested = '1' === $request->query->get('quarantineOverride');
		$quarantineOverrideUsed = false;
		try {
			foreach ($this->deliveryGuards as $deliveryGuard) {
				$deliveryGuard->assertCanDeliver($asset, $version->getChecksum(), $versionNumber, $user);
			}
		} catch (AccessDeniedHttpException $exception) {
			if (!$overrideRequested || !$this->isGranted('malware_scan.quarantine.manage')) {
				return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
			}
			$quarantineOverrideUsed = true;
			$auditRecorder?->record(
				sprintf('Downloaded quarantined digital asset #%s v%d with admin override', (string) $asset->getId(), $versionNumber),
				'updated',
				'digital_asset',
				$asset->getId(),
				null,
				null,
				['versionNumber' => $versionNumber, 'quarantineOverride' => true],
			);
		}

		$downloadName = $quarantineOverrideUsed ? 'quarantined.bin' : $version->getOriginalName();
		$response = $responseFactory->createResponse(
			$request,
			$version->getStorageKey(),
			$quarantineOverrideUsed ? 'application/octet-stream' : $version->getMimeType(),
			$downloadName,
			'private',
			$version->getChecksum(),
			(int) $version->getSize(),
			ResponseHeaderBag::DISPOSITION_ATTACHMENT,
			true,
		);
		if ($quarantineOverrideUsed) {
			$response->headers->set('X-Content-Type-Options', 'nosniff');
			$response->headers->set('Cache-Control', 'private, no-store');
		}

		return $response;
	}

	#[Route('/{id}/reprocess', name: 'reprocess', methods: ['POST'], requirements: ['id' => '\\d+'])]
	public function reprocess(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetManager $manager,
		DigitalAssetAccessPolicy $accessPolicy,
		DigitalAssetSerializer $serializer,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		try {
			$requestedLocale = $this->requestedLocale($request);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded assets can be reprocessed.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$manager->queueProcessing($asset, resetCompletedWorkflows: true);

		$auditRecorder?->record(
			sprintf('Queued reprocessing for digital asset #%s', (string) $asset->getId()),
			'updated',
			'digital_asset',
			$asset->getId(),
		);

		$serialized = $serializer->serialize($asset, $requestedLocale, true);
		$serialized['queued'] = true;

		return $this->json($serialized);
	}

	#[Route('/{id}/similar', name: 'similar', methods: ['GET'], requirements: ['id' => '\\d+'])]
	public function similar(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		PerceptualDuplicateFinder $perceptualDuplicates,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$rawDist = $request->query->get('maxDistance');
		$maxDistance = is_string($rawDist) && ctype_digit($rawDist) ? (int) $rawDist : null;
		$rawLimit = $request->query->get('limit');
		$limit = is_string($rawLimit) && ctype_digit($rawLimit) ? (int) $rawLimit : 10;

		$isGlobalAdmin = $accessPolicy->isGlobalAdmin($user);
		$scopeSiteIds = $isGlobalAdmin ? [] : $accessPolicy->getManageableSiteIds($user);

		$response = $this->json([
			'assetId' => $asset->getId(),
			'dhash' => $asset->getDhash(),
			'phash' => $asset->getPhash(),
			'similar' => $perceptualDuplicates->findSimilarToAsset(
				$asset,
				$scopeSiteIds,
				$isGlobalAdmin,
				$maxDistance,
				$limit,
				!$isGlobalAdmin,
			),
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/{id}/edits', name: 'edits_list', methods: ['GET'], requirements: ['id' => '\\d+'])]
	public function listEdits(
		int $id,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		DigitalAssetAccessPolicy $accessPolicy,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$token = $asset->getPublicToken();
		$currentVersion = $asset->getCurrentVersion();
		$items = [];
		foreach ($variants->findByAsset($asset) as $variant) {
			if (!$variant->isCustomEdit()) {
				continue;
			}
			$sourceVersion = $variant->getSourceVersion();
			$items[] = [
				'key' => $variant->getKey(),
				'editLabel' => $variant->getEditLabel(),
				'editRecipe' => $variant->getEditRecipe(),
				'mimeType' => $variant->getMimeType(),
				'format' => $variant->getFormat(),
				'quality' => $variant->getQuality(),
				'width' => $variant->getWidth(),
				'height' => $variant->getHeight(),
				'size' => $variant->getSize(),
				'checksum' => $variant->getChecksum(),
				'sourceVersion' => $sourceVersion,
				'isStale' => $asset->isUploaded() && null !== $sourceVersion && $sourceVersion > 0 && $sourceVersion !== $currentVersion,
				'updatedAt' => $variant->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
				'url' => '/assets/'.$token.'/'.$variant->getKey(),
				'versionedUrl' => DigitalAssetSerializer::buildAssetUrl($token, $variant->getKey(), $variant->getChecksum()),
			];
		}

		$response = $this->json(['edits' => $items]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/{id}/edits', name: 'edits_save', methods: ['POST'], requirements: ['id' => '\\d+'])]
	#[IsGranted('ROLE_ADMIN')]
	public function saveEdit(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		ImageEditRecipeValidator $recipeValidator,
		ImageEditManager $editManager,
		DigitalAssetSerializer $serializer,
		?LockFactory $lockFactory = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded image assets can be edited.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$payload = $this->payload($request);
		$variantKey = isset($payload['variantKey']) && is_string($payload['variantKey']) ? $payload['variantKey'] : '';
		$label = isset($payload['label']) && is_string($payload['label']) ? $payload['label'] : $variantKey;
		$rawRecipe = $payload['recipe'] ?? null;
		if (!is_array($rawRecipe)) {
			return $this->json(['error' => 'recipe must be a JSON object.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$normalizedKey = $recipeValidator->validateVariantKey($variantKey);
			$recipe = $recipeValidator->validate($rawRecipe);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$lock = $lockFactory?->createLock('digital_asset_mutate_'.$id, 60.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				return $this->json(['error' => 'Another mutation is already in progress for this asset.'], Response::HTTP_CONFLICT);
			}
		}

		try {
			$variant = $editManager->saveDerivedVariant($asset, $normalizedKey, $label, $recipe, $user);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\RuntimeException) {
			return $this->json(['error' => 'Image rendering failed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}

		$serializedAsset = $serializer->serialize($asset, null, true);
		$token = $asset->getPublicToken();

		return $this->json([
			'asset' => $serializedAsset,
			'variant' => [
				'key' => $variant->getKey(),
				'editLabel' => $variant->getEditLabel(),
				'editRecipe' => $variant->getEditRecipe(),
				'mimeType' => $variant->getMimeType(),
				'format' => $variant->getFormat(),
				'quality' => $variant->getQuality(),
				'width' => $variant->getWidth(),
				'height' => $variant->getHeight(),
				'size' => $variant->getSize(),
				'checksum' => $variant->getChecksum(),
				'sourceVersion' => $variant->getSourceVersion(),
				'isStale' => false,
				'updatedAt' => $variant->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
				'url' => '/assets/'.$token.'/'.$variant->getKey(),
				'versionedUrl' => DigitalAssetSerializer::buildAssetUrl($token, $variant->getKey(), $variant->getChecksum()),
			],
		]);
	}

	#[Route('/{id}/edits/save-as-asset', name: 'edits_save_as_asset', methods: ['POST'], requirements: ['id' => '\\d+'])]
	#[IsGranted('ROLE_ADMIN')]
	public function saveEditAsAsset(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		ImageEditRecipeValidator $recipeValidator,
		ImageEditManager $editManager,
		DigitalAssetSerializer $serializer,
		?LockFactory $lockFactory = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded image assets can be edited.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$payload = $this->payload($request);
		$title = isset($payload['title']) && is_string($payload['title']) ? $payload['title'] : '';
		$visibility = isset($payload['visibility']) && is_string($payload['visibility']) ? $payload['visibility'] : null;
		$folderId = isset($payload['folderId']) && (is_int($payload['folderId']) || is_string($payload['folderId'])) ? $payload['folderId'] : null;
		$siteIds = isset($payload['siteIds']) && is_array($payload['siteIds']) ? array_values($payload['siteIds']) : null;
		$rawRecipe = $payload['recipe'] ?? null;
		if (!is_array($rawRecipe)) {
			return $this->json(['error' => 'recipe must be a JSON object.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$recipe = $recipeValidator->validate($rawRecipe);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$lock = $lockFactory?->createLock('digital_asset_mutate_'.$id, 60.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				return $this->json(['error' => 'Another mutation is already in progress for this asset.'], Response::HTTP_CONFLICT);
			}
		}

		try {
			$newAsset = $editManager->saveAsNewAsset($asset, $title, $recipe, $user, $visibility, $siteIds, $folderId);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\RuntimeException) {
			return $this->json(['error' => 'Image rendering failed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}

		return $this->json($serializer->serialize($newAsset, null, false, [], 0), Response::HTTP_CREATED);
	}

	#[Route('/{id}/edits/{variantKey}', name: 'edits_delete', methods: ['DELETE'], requirements: ['id' => '\\d+', 'variantKey' => '[a-z][a-z0-9_-]{0,63}'])]
	#[IsGranted('ROLE_ADMIN')]
	public function deleteEdit(
		int $id,
		string $variantKey,
		DigitalAssetRepository $assets,
		DigitalAssetAccessPolicy $accessPolicy,
		ImageEditManager $editManager,
		DigitalAssetSerializer $serializer,
		?LockFactory $lockFactory = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		if (!$asset instanceof UploadedDigitalAsset) {
			return $this->json(['error' => 'Only uploaded image assets have derived edits.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$lock = $lockFactory?->createLock('digital_asset_mutate_'.$id, 60.0);
		$lockAcquired = false;
		if (null !== $lock) {
			$lockAcquired = $lock->acquire(false);
			if (!$lockAcquired) {
				return $this->json(['error' => 'Another mutation is already in progress for this asset.'], Response::HTTP_CONFLICT);
			}
		}

		try {
			$editManager->deleteDerivedVariant($asset, $variantKey, $user);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} finally {
			if ($lockAcquired) {
				$lock->release();
			}
		}

		return $this->json(['asset' => $serializer->serialize($asset, null, true)]);
	}

	#[Route('/{id}/signed-url', name: 'signed_url', methods: ['POST'], requirements: ['id' => '\\d+'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function signedUrl(
		int $id,
		Request $request,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		DigitalAssetAccessPolicy $accessPolicy,
		SiteRepository $sites,
		SiteRegistry $siteRegistry,
		AssetSignedUrlService $signedUrls,
		DigitalAssetVersionRepository $versions,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isGranted('ROLE_ADMIN')) {
			return $this->forbidden();
		}
		$asset = $assets->find($id);
		if (!$asset instanceof AbstractDigitalAsset || !$accessPolicy->canManageAsset($user, $asset)) {
			return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$variant = isset($payload['variant']) && is_string($payload['variant']) && '' !== trim($payload['variant']) ?
			trim($payload['variant']) :
			'original';
		$disposition = isset($payload['disposition']) && is_string($payload['disposition']) && '' !== trim($payload['disposition']) ?
			trim($payload['disposition']) :
			'inline';
		$ttlRaw = $payload['ttlSeconds'] ?? AssetSignedUrlService::DEFAULT_TTL_SECONDS;
		$ttlSeconds = filter_var($ttlRaw, FILTER_VALIDATE_INT);
		if (false === $ttlSeconds) {
			return $this->json(['error' => 'ttlSeconds must be an integer.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$version = null;
		if (array_key_exists('version', $payload) && null !== $payload['version'] && '' !== $payload['version']) {
			$parsedVersion = filter_var($payload['version'], FILTER_VALIDATE_INT);
			if (false === $parsedVersion || $parsedVersion < 1) {
				return $this->json(['error' => 'version must be a positive integer.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$version = $parsedVersion;
		}

		if (array_key_exists('siteId', $payload) && null !== $payload['siteId'] && '' !== $payload['siteId']) {
			if (!is_int($payload['siteId']) && !(is_string($payload['siteId']) && ctype_digit($payload['siteId']))) {
				return $this->json(['error' => 'siteId must be a positive integer.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$site = $sites->find((string) $payload['siteId']);
		} else {
			$site = $siteRegistry::getCurrent();
		}

		if (!$site instanceof Site || !$accessPolicy->canManageSite($user, $site) || !$asset->grantsAccessTo($site)) {
			return $this->json(['error' => 'Asset is not granted to the requested site.'], Response::HTTP_FORBIDDEN);
		}

		$sourceChecksum = $asset->getChecksum();
		if (null !== $version) {
			if ('original' !== $variant && $version !== $asset->getCurrentVersion()) {
				return $this->json(['error' => 'Only the "original" variant can be signed for historical asset versions.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$versionRecord = $versions->findByAssetAndVersion($asset, $version);
			if (!$versionRecord instanceof DigitalAssetVersion) {
				return $this->json(['error' => 'Asset version not found.'], Response::HTTP_NOT_FOUND);
			}
			$sourceChecksum = $versionRecord->getChecksum();
		}

		try {
			foreach ($this->deliveryGuards as $deliveryGuard) {
				$deliveryGuard->assertCanDeliver($asset, $sourceChecksum, $version, $user);
			}
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		if ('original' !== $variant && !$variants->findByAssetAndKey($asset, $variant) instanceof DigitalAssetVariant) {
			return $this->json(['error' => 'Asset variant not found.'], Response::HTTP_NOT_FOUND);
		}

		try {
			$signed = $signedUrls->generate($asset, $site, $variant, $ttlSeconds, $disposition, $version);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$auditRecorder?->record(
			sprintf('Generated signed URL for digital asset #%s (%s)', (string) $asset->getId(), $variant),
			'created',
			'digital_asset_signed_url',
			$asset->getId(),
			null,
			null,
			[
				'variant' => $variant,
				'siteId' => (string) $site->getId(),
				'disposition' => $disposition,
				'ttlSeconds' => $ttlSeconds,
				'expiresAt' => $signed['expiresAt'],
			],
		);

		return $this->json($signed, Response::HTTP_CREATED);
	}

	/**
	 * @return array{defaultLocale: ?string, supportedContentLocales: list<string>}
	 */
	private function resolveSiteLocales(Site $site, ?SiteRepository $siteRepository): array
	{
		$application = $siteRepository?->getApplicationBySite($site);
		$defaultLocale = $site->getDefaultLocale() ?? $application?->getDefaultLocale();
		$supported = $site->getSupportedContentLocales() ?? $application?->getSupportedContentLocales();

		return [
			'defaultLocale' => $defaultLocale?->getTag(),
			'supportedContentLocales' => null !== $supported ?
				array_map(static fn (LocaleTag $locale): string => $locale->getTag(), $supported) :
				[],
		];
	}

	private function requestedLocale(Request $request): ?LocaleTag
	{
		$locale = $request->query->get('locale');

		return is_string($locale) ? LocaleTag::tryFromString($locale) : null;
	}

	/** @return list<mixed> */
	private function siteIds(mixed $value): array
	{
		if (is_string($value)) {
			if ('' === trim($value)) {
				return [];
			}
			$value = json_decode($value, true);
		}
		if (!is_array($value)) {
			throw new \InvalidArgumentException('Site grants must be a list of site IDs.');
		}

		return array_values($value);
	}

	/** @return list<mixed> */
	private function idList(mixed $value, string $fieldName): array
	{
		if (null === $value || '' === $value) {
			return [];
		}
		if (is_string($value)) {
			$trimmed = trim($value);
			if ('' === $trimmed) {
				return [];
			}
			if (str_starts_with($trimmed, '[')) {
				$decoded = json_decode($trimmed, true);
				if (!is_array($decoded)) {
					throw new \InvalidArgumentException(sprintf('%s must be a list of IDs.', $fieldName));
				}

				return array_values($decoded);
			}

			return array_values(array_filter(array_map('trim', explode(',', $trimmed)), static fn (string $v): bool => '' !== $v));
		}
		if (!is_array($value)) {
			throw new \InvalidArgumentException(sprintf('%s must be a list of IDs.', $fieldName));
		}

		return array_values($value);
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$payload = json_decode($request->getContent(), true);

		return is_array($payload) ? $payload : [];
	}

	private function forbidden(): JsonResponse
	{
		return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
	}

	private function parseBool(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return 0 !== $value;
		}
		if (is_string($value)) {
			return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
		}

		return false;
	}
}
