<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Preview;

use iikiti\CMS\Content\Revision\RevisionSnapshot;

/**
 * In-memory, read-only container holding staged release overlays for the current
 * site-wide Release Preview request. Never mutates Doctrine-managed entities.
 */
final class ReleasePreviewOverlayBag
{
	/** @var array<string, RevisionSnapshot> keyed by "{objectType}:{objectId}" */
	private array $objectSnapshots = [];

	/** @var array<int, true> DbObject IDs made visible by this release */
	private array $includeObjectIds = [];

	/** @var array<int, true> DbObject IDs hidden (staged for unpublish) by this release */
	private array $excludeObjectIds = [];

	/** @var array<int, array<string, mixed>> keyed by NavigationMenu ID */
	private array $navigationMenus = [];

	/** @var array<string, array<string, mixed>> keyed by NavigationMenu slug */
	private array $navigationMenusBySlug = [];

	/** @var list<array<string, mixed>> staged redirect rule operations */
	private array $redirectRuleOps = [];

	/** @var list<array<string, mixed>> staged promotion operations */
	private array $promotionOps = [];

	/** @var array<int, bool> keyed by DigitalAsset ID (true = visible, false = hidden) */
	private array $digitalAssetVisibility = [];

	public function setObjectSnapshot(string $objectType, int $objectId, RevisionSnapshot $snapshot): void
	{
		$this->objectSnapshots[strtolower($objectType).':'.$objectId] = $snapshot;
	}

	public function getObjectSnapshot(string $objectType, int $objectId): ?RevisionSnapshot
	{
		return $this->objectSnapshots[strtolower($objectType).':'.$objectId] ?? null;
	}

	public function includeObjectId(int $objectId): void
	{
		$this->includeObjectIds[$objectId] = true;
		unset($this->excludeObjectIds[$objectId]);
	}

	public function excludeObjectId(int $objectId): void
	{
		$this->excludeObjectIds[$objectId] = true;
		unset($this->includeObjectIds[$objectId]);
	}

	/** @return list<int> */
	public function getIncludeObjectIds(): array
	{
		return array_keys($this->includeObjectIds);
	}

	/** @return list<int> */
	public function getExcludeObjectIds(): array
	{
		return array_keys($this->excludeObjectIds);
	}

	public function isObjectExcluded(int $objectId): bool
	{
		return isset($this->excludeObjectIds[$objectId]);
	}

	public function isObjectIncluded(int $objectId): bool
	{
		return isset($this->includeObjectIds[$objectId]);
	}

	/** @param array<string, mixed> $menuOverlay */
	public function setNavigationMenuOverlay(?int $menuId, ?string $slug, array $menuOverlay): void
	{
		if (null !== $menuId && $menuId > 0) {
			$this->navigationMenus[$menuId] = $menuOverlay;
		}
		if (null !== $slug && '' !== trim($slug)) {
			$this->navigationMenusBySlug[strtolower(trim($slug))] = $menuOverlay;
		}
	}

	/** @return array<string, mixed>|null */
	public function getNavigationMenuOverlay(?int $menuId = null, ?string $slug = null): ?array
	{
		if (null !== $menuId && isset($this->navigationMenus[$menuId])) {
			return $this->navigationMenus[$menuId];
		}
		if (null !== $slug && isset($this->navigationMenusBySlug[strtolower(trim($slug))])) {
			return $this->navigationMenusBySlug[strtolower(trim($slug))];
		}

		return null;
	}

	/** @param array<string, mixed> $op */
	public function addRedirectRuleOperation(array $op): void
	{
		$this->redirectRuleOps[] = $op;
	}

	/** @return list<array<string, mixed>> */
	public function getRedirectRuleOperations(): array
	{
		return $this->redirectRuleOps;
	}

	/** @param array<string, mixed> $op */
	public function addPromotionOperation(array $op): void
	{
		$this->promotionOps[] = $op;
	}

	/** @return list<array<string, mixed>> */
	public function getPromotionOperations(): array
	{
		return $this->promotionOps;
	}

	public function setDigitalAssetVisible(int $assetId, bool $visible): void
	{
		$this->digitalAssetVisibility[$assetId] = $visible;
	}

	public function getDigitalAssetVisibility(int $assetId): ?bool
	{
		return $this->digitalAssetVisibility[$assetId] ?? null;
	}
}
