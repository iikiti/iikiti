<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Adapter;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewOverlayBag;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\NavigationMenu;
use iikiti\CMS\Entity\Object\NavigationMenuItem;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\NavigationMenuItemRepository;
use iikiti\CMS\Repository\Object\NavigationMenuRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Web\Navigation\NavigationMenuService;
use iikiti\CMS\Web\Navigation\NavigationUrlValidator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Release adapter for {@see NavigationMenu} and its ordered {@see NavigationMenuItem} tree.
 */
final readonly class NavigationMenuReleaseAdapter implements ReleaseItemAdapterInterface
{
	public const ADAPTER_KEY = 'navigation_menu';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private NavigationMenuRepository $menus,
		private NavigationMenuItemRepository $menuItems,
		private NavigationMenuService $menuService,
		private NavigationUrlValidator $urlValidator,
		private PermissionChecker $permissionChecker,
		private ?RenderedFragmentCache $fragmentCache = null,
		private ?DatabaseCacheManager $dbCache = null,
	) {
	}

	#[\Override]
	public function getAdapterKey(): string
	{
		return self::ADAPTER_KEY;
	}

	#[\Override]
	public function getSupportedTargetTypes(): array
	{
		return ['navigation_menu', 'navigationmenu'];
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 40;
	}

	#[\Override]
	public function isAvailableForSite(Site $site): bool
	{
		return true;
	}

	#[\Override]
	public function authorizeItem(User $actor, Site $site, string $targetType, ?int $targetId, string $operation, string $action = 'write'): void
	{
		$permAction = 'publish' === $action ? 'write' : $action;
		if (!$this->permissionChecker->canAccess($actor, 'NavigationMenu', $permAction)) {
			throw new AccessDeniedHttpException('You do not have permission to manage Navigation Menus in this release.');
		}
	}

	#[\Override]
	public function validateAndNormalize(Site $site, ReleaseItemDraftInput $input): NormalizedReleaseItem
	{
		if (!in_array($input->operation, [ContentReleaseItem::OP_CREATE, ContentReleaseItem::OP_UPDATE, ContentReleaseItem::OP_DELETE], true)) {
			throw new BadRequestHttpException('Navigation menus support "create", "update", or "delete" operations.');
		}
		if (ContentReleaseItem::OP_CREATE !== $input->operation && (null === $input->targetId || $input->targetId <= 0)) {
			throw new BadRequestHttpException('targetId is required for navigation menu update/delete.');
		}
		if (ContentReleaseItem::OP_DELETE !== $input->operation) {
			if (!is_array($input->stagedPayload)) {
				throw new BadRequestHttpException('stagedPayload is required for navigation menu create/update.');
			}
			$this->validateStagedPayload($input->stagedPayload);
		}

		return new NormalizedReleaseItem(
			adapterKey: self::ADAPTER_KEY,
			targetType: 'navigation_menu',
			targetId: ContentReleaseItem::OP_CREATE === $input->operation ? null : $input->targetId,
			operation: $input->operation,
			stagedPayload: $input->stagedPayload,
			pinnedRevisionNumber: null,
			sortOrder: $input->sortOrder,
		);
	}

	#[\Override]
	public function captureBaseline(Site $site, ContentReleaseItem $item): ReleaseItemBaseline
	{
		$targetId = $item->getTargetId();
		if (null === $targetId) {
			return new ReleaseItemBaseline(null, null);
		}
		$menu = $this->findMenuInSite($targetId, $site);
		if (null === $menu) {
			return new ReleaseItemBaseline(null, null);
		}

		return new ReleaseItemBaseline(null, $this->hashSnapshot($this->snapshotMenu($menu)));
	}

	#[\Override]
	public function detectConflict(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict
	{
		$targetId = $item->getTargetId();
		if (ContentReleaseItem::OP_CREATE === $item->getOperation() || null === $targetId) {
			return null;
		}
		$menu = $this->findMenuInSite($targetId, $site);
		if (null === $menu) {
			return new ReleaseItemConflict($item->getId() ?? 0, self::ADAPTER_KEY, 'navigation_menu', $targetId, ReleaseItemConflict::CODE_TARGET_MISSING, sprintf('Navigation menu #%d no longer exists.', $targetId));
		}
		$currentHash = $this->hashSnapshot($this->snapshotMenu($menu));
		if (null !== $item->getBaselineHash() && $currentHash !== $item->getBaselineHash()) {
			return new ReleaseItemConflict($item->getId() ?? 0, self::ADAPTER_KEY, 'navigation_menu', $targetId, ReleaseItemConflict::CODE_LIVE_DIVERGED, sprintf('Navigation menu #%d was modified after staging.', $targetId));
		}

		return null;
	}

	#[\Override]
	public function describeDiff(Site $site, ContentReleaseItem $item): array
	{
		$targetId = $item->getTargetId();
		$menu = null !== $targetId ? $this->findMenuInSite($targetId, $site) : null;

		return [
			'adapterKey' => self::ADAPTER_KEY,
			'targetType' => 'navigation_menu',
			'targetId' => $targetId,
			'title' => $menu?->getName() ?? (is_string($item->getStagedPayload()['name'] ?? null) ? $item->getStagedPayload()['name'] : null),
			'operation' => $item->getOperation(),
			'before' => null !== $menu ? $this->snapshotMenu($menu) : null,
			'after' => $item->getStagedPayload(),
		];
	}

	#[\Override]
	public function applyPublish(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): array
	{
		$payload = $item->getStagedPayload() ?? [];
		$op = $item->getOperation();

		$actor = $this->resolveActor($ctx);

		if (ContentReleaseItem::OP_CREATE === $op) {
			$slug = is_string($payload['slug'] ?? null) ? $payload['slug'] : 'menu-'.bin2hex(random_bytes(4));
			$name = is_string($payload['name'] ?? null) || is_array($payload['name'] ?? null) ? $payload['name'] : $slug;
			$location = is_string($payload['location'] ?? null) ? $payload['location'] : null;
			$maxDepth = is_int($payload['maxDepth'] ?? null) ? $payload['maxDepth'] : 4;
			$description = is_string($payload['description'] ?? null) ? $payload['description'] : '';
			$menu = $this->menuService->createMenu((int) $site->getId(), $name, $slug, $location, $maxDepth, $description, $actor);
			$item->setTargetId((int) $menu->getId());
			if (is_array($payload['items'] ?? null)) {
				/** @var list<array<string, mixed>> $stagedItems */
				$stagedItems = array_values(array_filter($payload['items'], 'is_array'));
				$this->replaceMenuItems($menu, $stagedItems, $actor);
			}
			$this->entityManager->flush();

			return [
				'existed' => false,
				'createdId' => (int) $menu->getId(),
				'postPublishHash' => $this->hashSnapshot($this->snapshotMenu($menu)),
			];
		}

		$targetId = $item->getTargetId();
		$menu = null !== $targetId ? $this->findMenuInSite($targetId, $site) : null;
		if (null === $menu) {
			throw new NotFoundHttpException(sprintf('Navigation menu #%d not found.', (int) $targetId));
		}

		$snapshot = ['existed' => true, 'menu' => $this->snapshotMenu($menu)];

		if (ContentReleaseItem::OP_DELETE === $op) {
			$this->menuService->deleteMenu($menu);
			$this->entityManager->flush();
			$snapshot['postPublishDeleted'] = true;

			return $snapshot;
		}

		$this->menuService->updateMenu($menu, $payload);
		if (is_array($payload['items'] ?? null)) {
			/** @var list<array<string, mixed>> $stagedItems */
			$stagedItems = array_values(array_filter($payload['items'], 'is_array'));
			$this->replaceMenuItems($menu, $stagedItems, $actor);
		}
		$this->entityManager->flush();
		$snapshot['postPublishHash'] = $this->hashSnapshot($this->snapshotMenu($menu));

		return $snapshot;
	}

	#[\Override]
	public function applyRollback(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): void
	{
		$snapshot = $item->getRollbackSnapshot();
		if (null === $snapshot) {
			return;
		}
		$existed = true === ($snapshot['existed'] ?? false);
		$targetId = $item->getTargetId();

		if (!$existed) {
			if (null !== $targetId) {
				$menu = $this->findMenuInSite($targetId, $site);
				if (null !== $menu) {
					$this->menuService->deleteMenu($menu);
					$this->entityManager->flush();
				}
			}

			return;
		}

		$actor = $this->resolveActor($ctx);
		$menuData = is_array($snapshot['menu'] ?? null) ? $snapshot['menu'] : [];
		$menu = null !== $targetId ? $this->findMenuInSite($targetId, $site) : null;
		if (null === $menu && '' !== (string) ($menuData['slug'] ?? '')) {
			$menu = $this->menuService->createMenu(
				(int) $site->getId(),
				(string) ($menuData['name'] ?? $menuData['slug']),
				(string) $menuData['slug'],
				is_string($menuData['location'] ?? null) ? $menuData['location'] : null,
				is_int($menuData['maxDepth'] ?? null) ? $menuData['maxDepth'] : 4,
				is_string($menuData['description'] ?? null) ? $menuData['description'] : '',
				$actor,
			);
		}
		if (null !== $menu) {
			$this->menuService->updateMenu($menu, $menuData);
			if (is_array($menuData['items'] ?? null)) {
				/** @var list<array<string, mixed>> $restoredItems */
				$restoredItems = array_values(array_filter($menuData['items'], 'is_array'));
				$this->replaceMenuItems($menu, $restoredItems, $actor);
			}
			$this->entityManager->flush();
		}
	}

	#[\Override]
	public function detectPostReleaseDivergence(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict
	{
		$snapshot = $item->getRollbackSnapshot();
		$targetId = $item->getTargetId();
		if (null === $snapshot || null === $targetId) {
			return null;
		}
		$expectedHash = is_string($snapshot['postPublishHash'] ?? null) ? $snapshot['postPublishHash'] : null;
		if (null === $expectedHash) {
			return null;
		}
		$menu = $this->findMenuInSite($targetId, $site);
		if (null === $menu || $this->hashSnapshot($this->snapshotMenu($menu)) !== $expectedHash) {
			return new ReleaseItemConflict(
				$item->getId() ?? 0,
				self::ADAPTER_KEY,
				'navigation_menu',
				$targetId,
				ReleaseItemConflict::CODE_POST_RELEASE_DIVERGED,
				sprintf('Navigation menu #%d was modified after this release published it.', $targetId),
			);
		}

		return null;
	}

	#[\Override]
	public function afterCommit(Site $site, ContentReleaseItem $item, string $phase, ReleaseExecutionContext $ctx): void
	{
		$this->fragmentCache?->invalidateCmsDependencies();
		$this->dbCache?->invalidate(NavigationMenu::class);
		$this->dbCache?->invalidate(NavigationMenuItem::class);
	}

	#[\Override]
	public function buildPreviewOverlay(Site $site, ContentReleaseItem $item, ReleasePreviewOverlayBag $bag): void
	{
		$payload = $item->getStagedPayload() ?? [];
		$slug = is_string($payload['slug'] ?? null) ? $payload['slug'] : null;
		if (null === $slug && null !== $item->getTargetId()) {
			$slug = $this->findMenuInSite($item->getTargetId(), $site)?->getSlug();
		}
		$bag->setNavigationMenuOverlay($item->getTargetId(), $slug, [
			'operation' => $item->getOperation(),
			'payload' => $payload,
		]);
	}

	private function findMenuInSite(int $menuId, Site $site): ?NavigationMenu
	{
		$menu = $this->menus->find($menuId);
		if (!$menu instanceof NavigationMenu) {
			return null;
		}
		// Strict tenant isolation: never allow site-scoped releases to mutate global (site_id = 0) menus.
		if ((int) $menu->getSiteId() !== (int) $site->getId()) {
			return null;
		}

		return $menu;
	}

	/** @return array<string, mixed> */
	private function snapshotMenu(NavigationMenu $menu): array
	{
		$items = [];
		foreach ($this->menuItems->findByMenu((int) $menu->getId(), (int) $menu->getSiteId()) as $mi) {
			$items[] = [
				'id' => (int) $mi->getId(),
				'parentId' => $mi->getParentId(),
				'position' => $mi->getPosition(),
				'itemType' => $mi->getItemType()->value,
				'targetId' => $mi->getTargetId(),
				'targetType' => $mi->getTargetType(),
				'enabled' => $mi->isEnabled(),
				'label' => $mi->getRawLabel(),
				'url' => $mi->getRawUrl(),
				'options' => $mi->getOptions(),
			];
		}

		return [
			'slug' => $menu->getSlug(),
			'name' => $menu->getName(),
			'description' => $menu->getDescription(),
			'location' => $menu->getLocation(),
			'maxDepth' => $menu->getMaxDepth(),
			'items' => $items,
		];
	}

	/** @param array<string, mixed> $snapshot */
	private function hashSnapshot(array $snapshot): string
	{
		return hash('sha256', json_encode($snapshot, \JSON_THROW_ON_ERROR));
	}

	/** @param list<array<string, mixed>> $stagedItems */
	private function replaceMenuItems(NavigationMenu $menu, array $stagedItems, User $actor): void
	{
		$existing = $this->menuItems->findByMenu((int) $menu->getId(), (int) $menu->getSiteId());
		foreach ($existing as $oldItem) {
			$this->entityManager->remove($oldItem);
		}
		$this->entityManager->flush();

		// Topologically create parents before children and remap old staged IDs -> newly created IDs.
		/** @var array<int, int> $idMap */
		$idMap = [];
		$pending = array_values(array_filter($stagedItems, 'is_array'));
		$maxPasses = count($pending) + 1;

		for ($pass = 0; $pass < $maxPasses && [] !== $pending; ++$pass) {
			$remaining = [];
			$progressed = false;
			foreach ($pending as $idx => $itemData) {
				$oldParentId = is_numeric($itemData['parentId'] ?? null) ? (int) $itemData['parentId'] : null;
				if (null !== $oldParentId && !isset($idMap[$oldParentId])) {
					$remaining[] = $itemData;
					continue;
				}
				$oldId = is_numeric($itemData['id'] ?? null) ? (int) $itemData['id'] : null;
				$createData = $itemData;
				unset($createData['id']);
				$createData['parentId'] = null !== $oldParentId ? $idMap[$oldParentId] : null;
				$createData['position'] = is_int($itemData['position'] ?? null) ? $itemData['position'] : $idx;
				$created = $this->menuService->createItem($menu, $createData, $actor);
				if (null !== $oldId && null !== $created->getId()) {
					$idMap[$oldId] = (int) $created->getId();
				}
				$progressed = true;
			}
			if (!$progressed) {
				// Orphaned parentId fallback: attach remaining items to root rather than crashing.
				foreach ($remaining as $idx => $itemData) {
					$createData = $itemData;
					unset($createData['id']);
					$createData['parentId'] = null;
					$createData['position'] = is_int($itemData['position'] ?? null) ? $itemData['position'] : $idx;
					$this->menuService->createItem($menu, $createData, $actor);
				}
				break;
			}
			$pending = $remaining;
		}
	}

	/** @param array<string, mixed> $payload */
	private function validateStagedPayload(array $payload): void
	{
		if (isset($payload['maxDepth']) && (!is_int($payload['maxDepth']) || $payload['maxDepth'] < 1 || $payload['maxDepth'] > 6)) {
			throw new BadRequestHttpException('Navigation menu maxDepth must be an integer between 1 and 6.');
		}
		if (is_array($payload['items'] ?? null)) {
			foreach ($payload['items'] as $idx => $item) {
				if (!is_array($item)) {
					throw new BadRequestHttpException(sprintf('Invalid menu item at index %d.', $idx));
				}
				$rawUrl = $item['url'] ?? null;
				if (is_string($rawUrl) && '' !== trim($rawUrl)) {
					$this->urlValidator->validateUrl($rawUrl);
				}
			}
		}
	}

	private function resolveActor(ReleaseExecutionContext $ctx): User
	{
		if (null !== $ctx->actor) {
			return $ctx->actor;
		}
		$creatorId = $ctx->release->getCreatorId();
		if (null !== $creatorId) {
			$creator = $this->entityManager->find(User::class, (int) $creatorId);
			if ($creator instanceof User) {
				return $creator;
			}
		}

		throw new \RuntimeException('Unable to resolve an actor user for NavigationMenu release execution.');
	}
}
