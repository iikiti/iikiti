<?php

declare(strict_types=1);

namespace iikiti\CMS\DigitalAsset\ImageEdit;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Service\DigitalAssetManager;
use iikiti\CMS\Storage\AssetStorageInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Orchestrates lifecycle management for non-destructive image edits:
 * rendering derived {@see DigitalAssetVariant} rows, deleting custom edits,
 * saving edits as standalone assets, enforcing source/watermark security guards
 * and cache invalidation, auditing, and dispatching post-commit events/pipelines.
 */
final class ImageEditManager
{
	public const MAX_EDIT_LABEL_LENGTH = 120;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DigitalAssetRepository $assets,
		private readonly DigitalAssetVariantRepository $variants,
		private readonly DigitalAssetAccessPolicy $accessPolicy,
		private readonly AssetStorageInterface $storage,
		private readonly ImageEditRenderer $renderer,
		private readonly ImageEditRecipeValidator $validator,
		private readonly DigitalAssetManager $assetManager,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly Filesystem $filesystem = new Filesystem(),
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		/** @var iterable<DigitalAssetDeliveryGuardInterface> */
		#[AutowireIterator('iikiti.digital_asset_delivery_guard')]
		private readonly iterable $deliveryGuards = [],
		private readonly ?CacheTagInvalidator $cacheTagInvalidator = null,
	) {
	}

	public function saveDerivedVariant(
		UploadedDigitalAsset $asset,
		string $variantKey,
		string $label,
		ImageEditRecipe $recipe,
		User $user,
	): DigitalAssetVariant {
		$this->assertCanEditSource($asset, $user);
		$normalizedKey = $this->validator->validateVariantKey($variantKey);
		$normalizedLabel = trim($label);
		if ('' === $normalizedLabel) {
			$normalizedLabel = $normalizedKey;
		}
		if (mb_strlen($normalizedLabel) > self::MAX_EDIT_LABEL_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Variant label must not exceed %d characters.', self::MAX_EDIT_LABEL_LENGTH));
		}

		$sourceKey = $asset->getStorageKey();
		if (null === $sourceKey) {
			throw new \RuntimeException('Source asset has no stored binary.');
		}

		$targetSiteIds = $this->assetSiteIds($asset);
		$rendered = $this->renderWithWatermark($asset, $sourceKey, $recipe, $user, $targetSiteIds, $asset->getVisibility());
		$storageKey = null;
		$previousStorageKey = null;
		$now = new \DateTimeImmutable();

		try {
			$storageKey = $this->storage->storeTemporaryFile($rendered['path'], $rendered['mimeType']);
			$existing = $this->variants->findByAssetAndKey($asset, $normalizedKey);

			if (null !== $existing) {
				if (!$existing->isCustomEdit() && !str_starts_with($existing->getKey(), 'edit_')) {
					throw new \InvalidArgumentException(sprintf('Variant key "%s" is reserved by a system processor.', $normalizedKey));
				}
				$previousStorageKey = $existing->getStorageKey();
				$existing->
					setStorageKey($storageKey)->
					setMimeType($rendered['mimeType'])->
					setSize($rendered['size'])->
					setWidth($rendered['width'])->
					setHeight($rendered['height'])->
					setChecksum($rendered['checksum'])->
					setFormat($rendered['format'])->
					setQuality($rendered['quality'])->
					setFocalCrop(null !== $recipe->crop)->
					setIsCustomEdit(true)->
					setEditLabel($normalizedLabel)->
					setEditRecipe($recipe->toArray())->
					setSourceVersion($asset->getCurrentVersion())->
					setCreatedById($user->getId())->
					setUpdatedAt($now);
				$variant = $existing;
			} else {
				$variant = new DigitalAssetVariant(
					$asset,
					$normalizedKey,
					$storageKey,
					$rendered['mimeType'],
					$rendered['size'],
					$rendered['width'],
					$rendered['height'],
					$rendered['checksum'],
					$rendered['format'],
					$rendered['quality'],
					null !== $recipe->crop,
				);
				$variant->
					setIsCustomEdit(true)->
					setEditLabel($normalizedLabel)->
					setEditRecipe($recipe->toArray())->
					setSourceVersion($asset->getCurrentVersion())->
					setCreatedById($user->getId())->
					setUpdatedAt($now);
				$this->entityManager->persist($variant);
			}

			$this->entityManager->flush();
		} catch (\Throwable $exception) {
			if (null !== $storageKey) {
				try {
					$this->storage->delete($storageKey);
				} catch (\Throwable) {
					// Best-effort cleanup of newly stored variant blob on failure.
				}
			}
			throw $exception;
		} finally {
			$this->filesystem->remove($rendered['path']);
		}

		if (null !== $previousStorageKey && $previousStorageKey !== $storageKey) {
			try {
				$this->storage->delete($previousStorageKey);
			} catch (\Throwable) {
				// Best-effort cleanup of superseded variant blob.
			}
		}

		$assetId = $asset->getId();
		$siteId = (int) $asset->getSiteId();
		$this->invalidateAssetCache($assetId);

		$this->auditRecorder?->record(
			sprintf('Saved derived image edit "%s" (%s) on asset #%s', $normalizedLabel, $normalizedKey, (string) ($assetId ?? '')),
			'digital_asset_edit_saved',
			'digital_asset',
			$assetId,
			[],
			[
				'variantKey' => $normalizedKey,
				'label' => $normalizedLabel,
				'sourceVersion' => $asset->getCurrentVersion(),
				'mimeType' => $rendered['mimeType'],
				'width' => $rendered['width'],
				'height' => $rendered['height'],
			],
			siteId: $siteId > 0 ? $siteId : null,
		);

		$this->eventDispatcher->dispatch(new DigitalAssetEvent($asset), DigitalAssetEvents::VARIANT_EDITED);

		if (null !== $this->pipelineDispatcher && null !== $assetId) {
			$this->pipelineDispatcher->dispatch(
				$siteId,
				'core.asset.variant_edited',
				[
					'asset' => [
						'id' => (int) $assetId,
						'publicToken' => $asset->getPublicToken(),
						'title' => $asset->getTitle(),
						'mimeType' => $asset->getMimeType(),
						'variantKey' => $normalizedKey,
					],
					'variantKey' => $normalizedKey,
				],
			);
		}

		return $variant;
	}

	public function deleteDerivedVariant(UploadedDigitalAsset $asset, string $variantKey, User $user): void
	{
		if (!$this->accessPolicy->canManageAsset($user, $asset)) {
			throw new AccessDeniedHttpException('You cannot delete edits on assets shared with sites you do not administer.');
		}

		$normalizedKey = $this->validator->validateVariantKey($variantKey);
		$variant = $this->variants->findByAssetAndKey($asset, $normalizedKey);
		if (!$variant instanceof DigitalAssetVariant) {
			throw new \InvalidArgumentException(sprintf('Derived variant "%s" was not found.', $normalizedKey));
		}
		if (!$variant->isCustomEdit()) {
			throw new \InvalidArgumentException(sprintf('Variant "%s" is not a custom edit and cannot be deleted here.', $normalizedKey));
		}

		$storageKey = $variant->getStorageKey();
		$label = $variant->getEditLabel() ?? $normalizedKey;

		$this->entityManager->remove($variant);
		$this->entityManager->flush();

		try {
			$this->storage->delete($storageKey);
		} catch (\Throwable) {
			// Best-effort cleanup of deleted variant blob.
		}

		$assetId = $asset->getId();
		$siteId = (int) $asset->getSiteId();
		$this->invalidateAssetCache($assetId);

		$this->auditRecorder?->record(
			sprintf('Deleted derived image edit "%s" (%s) from asset #%s', $label, $normalizedKey, (string) ($assetId ?? '')),
			'digital_asset_edit_deleted',
			'digital_asset',
			$assetId,
			['variantKey' => $normalizedKey, 'label' => $label],
			[],
			siteId: $siteId > 0 ? $siteId : null,
		);

		$this->eventDispatcher->dispatch(new DigitalAssetEvent($asset), DigitalAssetEvents::VARIANT_EDITED);
	}

	/**
	 * Renders a recipe and saves the output as a standalone {@see UploadedDigitalAsset},
	 * preventing rights laundering by blocking expired `make_private` sources and
	 * propagating licensing/expiration metadata to the derived asset.
	 *
	 * @param list<mixed>|null $siteIds
	 */
	public function saveAsNewAsset(
		UploadedDigitalAsset $asset,
		string $title,
		ImageEditRecipe $recipe,
		User $user,
		?string $visibility = null,
		?array $siteIds = null,
		int|string|null $folderId = null,
	): UploadedDigitalAsset {
		$this->assertCanEditSource($asset, $user);

		if ($asset->isExpired() && AbstractDigitalAsset::EXPIRY_ACTION_MAKE_PRIVATE === $asset->getExpiryAction()) {
			throw new AccessDeniedHttpException('Cannot create a new asset from an expired asset with make_private enforcement.');
		}

		$sourceKey = $asset->getStorageKey();
		if (null === $sourceKey) {
			throw new \RuntimeException('Source asset has no stored binary.');
		}

		$resolvedVisibility = null !== $visibility && in_array(strtolower(trim($visibility)), ['public', 'private'], true) ?
			strtolower(trim($visibility)) :
			$asset->getVisibility();

		$resolvedSiteIds = null !== $siteIds && [] !== $siteIds ?
			$siteIds :
			$this->assetSiteIds($asset);

		$resolvedFolderId = $folderId ?? $asset->getFolder()?->getId();
		$targetSiteIdStrings = array_values(array_unique(array_filter(
			array_map(static fn (mixed $id): string => trim((string) $id), $resolvedSiteIds),
			static fn (string $id): bool => '' !== $id && ctype_digit($id),
		)));

		$rendered = $this->renderWithWatermark($asset, $sourceKey, $recipe, $user, $targetSiteIdStrings, $resolvedVisibility);

		try {
			$baseName = pathinfo($asset->getOriginalName() ?? $asset->getTitle(), PATHINFO_FILENAME);
			$originalName = sprintf('%s-edited.%s', '' !== $baseName ? $baseName : 'image', $rendered['format']);
			$newAsset = $this->assetManager->createFromLocalPath(
				$rendered['path'],
				$originalName,
				'' !== trim($title) ? trim($title) : $asset->getTitle().' (Edited)',
				$resolvedVisibility,
				$resolvedSiteIds,
				$user,
				$resolvedFolderId,
			);
		} finally {
			$this->filesystem->remove($rendered['path']);
		}

		// Propagate source licensing & expiration metadata so derived assets cannot launder rights.
		$licenseDirty = false;
		if (null !== $asset->getLicenseType()) {
			$newAsset->setLicenseType($asset->getLicenseType());
			$licenseDirty = true;
		}
		if (null !== $asset->getLicenseHolder()) {
			$newAsset->setLicenseHolder($asset->getLicenseHolder());
			$licenseDirty = true;
		}
		if (null !== $asset->getLicenseUrl()) {
			$newAsset->setLicenseUrl($asset->getLicenseUrl());
			$licenseDirty = true;
		}
		if (null !== $asset->getLicenseNotes()) {
			$newAsset->setLicenseNotes($asset->getLicenseNotes());
			$licenseDirty = true;
		}
		if (null !== $asset->getExpiresAt()) {
			$newAsset->setExpiresAt($asset->getExpiresAt());
			$licenseDirty = true;
		}
		if (null !== $asset->getExpiryAction()) {
			$newAsset->setExpiryAction($asset->getExpiryAction());
			$licenseDirty = true;
		}
		if ($licenseDirty) {
			$this->entityManager->flush();
		}

		$siteId = (int) $newAsset->getSiteId();
		$this->auditRecorder?->record(
			sprintf('Created derived digital asset #%s from asset #%s', (string) ($newAsset->getId() ?? ''), (string) ($asset->getId() ?? '')),
			'digital_asset_derived_created',
			'digital_asset',
			$newAsset->getId(),
			['sourceAssetId' => $asset->getId(), 'sourceVersion' => $asset->getCurrentVersion()],
			['derivedAssetId' => $newAsset->getId(), 'title' => $newAsset->getTitle()],
			siteId: $siteId > 0 ? $siteId : null,
		);

		return $newAsset;
	}

	private function assertCanEditSource(UploadedDigitalAsset $asset, User $user): void
	{
		if (!$this->accessPolicy->canManageAsset($user, $asset)) {
			throw new AccessDeniedHttpException('You cannot edit assets shared with sites you do not administer.');
		}
		$mime = strtolower(trim($asset->getMimeType()));
		if (!in_array($mime, ImageEditRenderer::ALLOWED_RASTER_MIME_TYPES, true)) {
			throw new \InvalidArgumentException('Only raster image assets (JPEG, PNG, GIF, WebP, AVIF) can be edited.');
		}
		foreach ($this->deliveryGuards as $guard) {
			$guard->assertCanDeliver($asset, $asset->getChecksum(), $asset->getCurrentVersion(), $user);
		}
	}

	/**
	 * Authorizes watermark asset access BEFORE inspecting MIME type to avoid
	 * cross-tenant existence/MIME oracles, enforces target site-grant subsetting,
	 * and blocks private watermark pixels from being baked onto public outputs.
	 *
	 * @param list<string> $targetSiteIds
	 */
	private function authorizeWatermarkAsset(
		int $watermarkAssetId,
		User $user,
		array $targetSiteIds,
		string $targetVisibility,
	): UploadedDigitalAsset {
		$watermark = $this->assets->find($watermarkAssetId);
		if (!$watermark instanceof UploadedDigitalAsset) {
			throw new AccessDeniedHttpException('The selected watermark asset is not available or you do not have permission to use it.');
		}

		$canManage = $this->accessPolicy->canManageAsset($user, $watermark);
		if (!$canManage) {
			$wmSiteIds = [];
			foreach ($watermark->getAccessSites() as $site) {
				$wmSiteIds[(string) $site->getId()] = true;
			}
			$targetMap = array_fill_keys($targetSiteIds, true);
			if ([] === $targetMap || [] !== array_diff_key($targetMap, $wmSiteIds)) {
				throw new AccessDeniedHttpException('The selected watermark asset is not available or you do not have permission to use it.');
			}
			if (AbstractDigitalAsset::VISIBILITY_PUBLIC === $targetVisibility && $watermark->isEffectivelyPrivate()) {
				throw new AccessDeniedHttpException('A private watermark asset cannot be composited onto a public target asset.');
			}
		}

		if ($watermark->isExpired() && AbstractDigitalAsset::EXPIRY_ACTION_MAKE_PRIVATE === $watermark->getExpiryAction()) {
			throw new AccessDeniedHttpException('The selected watermark asset has expired and cannot be used.');
		}

		foreach ($this->deliveryGuards as $guard) {
			$guard->assertCanDeliver($watermark, $watermark->getChecksum(), $watermark->getCurrentVersion(), $user);
		}

		$wmMime = strtolower(trim($watermark->getMimeType()));
		if (!in_array($wmMime, ImageEditRenderer::ALLOWED_RASTER_MIME_TYPES, true)) {
			throw new \InvalidArgumentException('Watermark asset must be a raster image (JPEG, PNG, GIF, WebP, AVIF).');
		}

		if (null === $watermark->getStorageKey()) {
			throw new \RuntimeException('Watermark asset has no stored binary.');
		}

		return $watermark;
	}

	/**
	 * @param list<string> $targetSiteIds
	 *
	 * @return array{
	 *     path: string,
	 *     mimeType: string,
	 *     format: string,
	 *     quality: ?int,
	 *     width: int,
	 *     height: int,
	 *     size: int,
	 *     checksum: string,
	 * }
	 */
	private function renderWithWatermark(
		UploadedDigitalAsset $asset,
		string $sourceKey,
		ImageEditRecipe $recipe,
		User $user,
		array $targetSiteIds,
		string $targetVisibility,
	): array {
		$sourceExt = pathinfo($sourceKey, PATHINFO_EXTENSION);
		$localSource = $this->storage->materializeToLocalTemp($sourceKey, '' !== $sourceExt ? $sourceExt : null);
		$localWatermark = null;

		try {
			$watermarkPath = null;
			if (null !== $recipe->watermark && 'image' === $recipe->watermark['type'] && isset($recipe->watermark['assetId'])) {
				$watermarkAsset = $this->authorizeWatermarkAsset(
					$recipe->watermark['assetId'],
					$user,
					$targetSiteIds,
					$targetVisibility,
				);
				$wmKey = (string) $watermarkAsset->getStorageKey();
				$wmExt = pathinfo($wmKey, PATHINFO_EXTENSION);
				$localWatermark = $this->storage->materializeToLocalTemp($wmKey, '' !== $wmExt ? $wmExt : null);
				$watermarkPath = $localWatermark->path;
			}

			return $this->renderer->render($localSource->path, $asset->getMimeType(), $recipe, $watermarkPath);
		} finally {
			$localWatermark?->cleanup();
			$localSource->cleanup();
		}
	}

	/**
	 * @return list<string>
	 */
	private function assetSiteIds(AbstractDigitalAsset $asset): array
	{
		$ids = [];
		foreach ($asset->getAccessSites() as $site) {
			$sid = $site->getId();
			if (null !== $sid) {
				$ids[] = (string) $sid;
			}
		}

		return $ids;
	}

	private function invalidateAssetCache(int|string|null $assetId): void
	{
		if (null === $this->cacheTagInvalidator || null === $assetId) {
			return;
		}
		$this->cacheTagInvalidator->invalidate(0, ['obj_'.(string) $assetId]);
	}
}
