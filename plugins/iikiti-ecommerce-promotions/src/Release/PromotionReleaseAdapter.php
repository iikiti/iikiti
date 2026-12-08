<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Release;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Release\Adapter\NormalizedReleaseItem;
use iikiti\CMS\Content\Release\Adapter\ReleaseExecutionContext;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterInterface;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemBaseline;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemConflict;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemDraftInput;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewOverlayBag;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\Extension\EcommercePromotions\Entity\Promotion;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Release adapter for {@see Promotion} in `iikiti-ecommerce-promotions`.
 */
final readonly class PromotionReleaseAdapter implements ReleaseItemAdapterInterface
{
	public const ADAPTER_KEY = 'ecommerce_promotion';
	private const PLUGIN_SLUG = 'iikiti-ecommerce-promotions';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private PermissionChecker $permissionChecker,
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
		return ['ecommerce_promotion', 'promotion'];
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 60;
	}

	#[\Override]
	public function isAvailableForSite(Site $site): bool
	{
		return $this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site);
	}

	#[\Override]
	public function authorizeItem(User $actor, Site $site, string $targetType, ?int $targetId, string $operation, string $action = 'write'): void
	{
		if (!$this->permissionChecker->canAccess($actor, 'Site', 'write')) {
			throw new AccessDeniedHttpException('You do not have permission to manage E-Commerce Promotions in this release.');
		}
	}

	#[\Override]
	public function validateAndNormalize(Site $site, ReleaseItemDraftInput $input): NormalizedReleaseItem
	{
		$allowed = [
			ContentReleaseItem::OP_CREATE,
			ContentReleaseItem::OP_UPDATE,
			ContentReleaseItem::OP_ENABLE,
			ContentReleaseItem::OP_DISABLE,
			ContentReleaseItem::OP_DELETE,
		];
		if (!in_array($input->operation, $allowed, true)) {
			throw new BadRequestHttpException('Promotions support create, update, enable, disable, or delete operations.');
		}
		if (ContentReleaseItem::OP_CREATE !== $input->operation && (null === $input->targetId || $input->targetId <= 0)) {
			throw new BadRequestHttpException('targetId is required for promotion update/enable/disable/delete.');
		}
		$payload = $input->stagedPayload ?? [];
		if (ContentReleaseItem::OP_CREATE === $input->operation && (!is_string($payload['name'] ?? null) || '' === trim($payload['name']))) {
			throw new BadRequestHttpException('name is required when staging a new promotion.');
		}
		if (in_array($input->operation, [ContentReleaseItem::OP_CREATE, ContentReleaseItem::OP_UPDATE], true)) {
			$this->validatePromotionPayload($payload);
		}

		return new NormalizedReleaseItem(
			adapterKey: self::ADAPTER_KEY,
			targetType: 'ecommerce_promotion',
			targetId: ContentReleaseItem::OP_CREATE === $input->operation ? null : $input->targetId,
			operation: $input->operation,
			stagedPayload: $payload,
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
		$promo = $this->findInSite($targetId, $site);
		if (null === $promo) {
			return new ReleaseItemBaseline(null, null);
		}

		return new ReleaseItemBaseline(null, hash('sha256', json_encode($this->snapshotPromotion($promo), \JSON_THROW_ON_ERROR)));
	}

	#[\Override]
	public function detectConflict(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict
	{
		$targetId = $item->getTargetId();
		if (ContentReleaseItem::OP_CREATE === $item->getOperation() || null === $targetId) {
			return null;
		}
		$promo = $this->findInSite($targetId, $site);
		if (null === $promo) {
			return new ReleaseItemConflict($item->getId() ?? 0, self::ADAPTER_KEY, 'ecommerce_promotion', $targetId, ReleaseItemConflict::CODE_TARGET_MISSING, sprintf('Promotion #%d no longer exists.', $targetId));
		}
		$currentHash = hash('sha256', json_encode($this->snapshotPromotion($promo), \JSON_THROW_ON_ERROR));
		if (null !== $item->getBaselineHash() && $currentHash !== $item->getBaselineHash()) {
			return new ReleaseItemConflict($item->getId() ?? 0, self::ADAPTER_KEY, 'ecommerce_promotion', $targetId, ReleaseItemConflict::CODE_LIVE_DIVERGED, sprintf('Promotion #%d changed after it was staged.', $targetId));
		}

		return null;
	}

	#[\Override]
	public function describeDiff(Site $site, ContentReleaseItem $item): array
	{
		$targetId = $item->getTargetId();
		$promo = null !== $targetId ? $this->findInSite($targetId, $site) : null;

		return [
			'adapterKey' => self::ADAPTER_KEY,
			'targetType' => 'ecommerce_promotion',
			'targetId' => $targetId,
			'title' => $promo?->getName() ?? (is_string($item->getStagedPayload()['name'] ?? null) ? $item->getStagedPayload()['name'] : null),
			'operation' => $item->getOperation(),
			'before' => null !== $promo ? $this->snapshotPromotion($promo) : null,
			'after' => $item->getStagedPayload(),
		];
	}

	#[\Override]
	public function applyPublish(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): array
	{
		$payload = $item->getStagedPayload() ?? [];
		$op = $item->getOperation();

		if (ContentReleaseItem::OP_CREATE === $op) {
			$promo = new Promotion(
				(int) $site->getId(),
				(string) ($payload['name'] ?? 'Campaign Promotion'),
				is_int($payload['priority'] ?? null) ? $payload['priority'] : 0,
				true === ($payload['exclusive'] ?? false),
			);
			$this->applyFields($promo, $payload);
			$this->entityManager->persist($promo);
			$this->entityManager->flush();
			$item->setTargetId($promo->getId());

			return ['existed' => false, 'createdId' => $promo->getId(), 'postPublishHash' => hash('sha256', json_encode($this->snapshotPromotion($promo), \JSON_THROW_ON_ERROR))];
		}

		$targetId = $item->getTargetId();
		$promo = null !== $targetId ? $this->findInSite($targetId, $site) : null;
		if (null === $promo) {
			throw new NotFoundHttpException(sprintf('Promotion #%d not found.', (int) $targetId));
		}

		$snapshot = ['existed' => true, 'promotion' => $this->snapshotPromotion($promo)];

		match ($op) {
			ContentReleaseItem::OP_ENABLE => $promo->setEnabled(true),
			ContentReleaseItem::OP_DISABLE => $promo->setEnabled(false),
			ContentReleaseItem::OP_UPDATE => $this->applyFields($promo, $payload),
			ContentReleaseItem::OP_DELETE => $this->entityManager->remove($promo),
			default => null,
		};
		$this->entityManager->flush();
		if (ContentReleaseItem::OP_DELETE !== $op) {
			$snapshot['postPublishHash'] = hash('sha256', json_encode($this->snapshotPromotion($promo), \JSON_THROW_ON_ERROR));
		}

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
				$promo = $this->findInSite($targetId, $site);
				if (null !== $promo) {
					$this->entityManager->remove($promo);
					$this->entityManager->flush();
				}
			}

			return;
		}

		$data = is_array($snapshot['promotion'] ?? null) ? $snapshot['promotion'] : [];
		$promo = null !== $targetId ? $this->findInSite($targetId, $site) : null;
		if (null === $promo) {
			$promo = new Promotion(
				(int) $site->getId(),
				(string) ($data['name'] ?? 'Restored Promotion'),
				is_int($data['priority'] ?? null) ? $data['priority'] : 0,
				true === ($data['exclusive'] ?? false),
			);
			$this->entityManager->persist($promo);
		}
		$this->applyFields($promo, $data);
		$this->entityManager->flush();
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
		$promo = $this->findInSite($targetId, $site);
		if (null === $promo || hash('sha256', json_encode($this->snapshotPromotion($promo), \JSON_THROW_ON_ERROR)) !== $expectedHash) {
			return new ReleaseItemConflict(
				$item->getId() ?? 0,
				self::ADAPTER_KEY,
				'ecommerce_promotion',
				$targetId,
				ReleaseItemConflict::CODE_POST_RELEASE_DIVERGED,
				sprintf('Promotion #%d was modified after this release published it.', $targetId),
			);
		}

		return null;
	}

	#[\Override]
	public function afterCommit(Site $site, ContentReleaseItem $item, string $phase, ReleaseExecutionContext $ctx): void
	{
		// Promotions are evaluated live from DB/overlay; no extra cache pool to purge.
	}

	#[\Override]
	public function buildPreviewOverlay(Site $site, ContentReleaseItem $item, ReleasePreviewOverlayBag $bag): void
	{
		$bag->addPromotionOperation([
			'operation' => $item->getOperation(),
			'targetId' => $item->getTargetId(),
			'payload' => $item->getStagedPayload() ?? [],
		]);
	}

	private function findInSite(int $id, Site $site): ?Promotion
	{
		$promo = $this->entityManager->find(Promotion::class, $id);
		if (!$promo instanceof Promotion || $promo->getSiteId() !== (int) $site->getId()) {
			return null;
		}

		return $promo;
	}

	/** @return array<string, mixed> */
	private function snapshotPromotion(Promotion $promo): array
	{
		return [
			'name' => $promo->getName(),
			'priority' => $promo->getPriority(),
			'exclusive' => $promo->isExclusive(),
			'enabled' => $promo->isEnabled(),
			'rules' => $promo->getRulesJson(),
			'actions' => $promo->getActionsJson(),
			'startsAt' => $promo->getStartsAt()?->format(\DateTimeInterface::ATOM),
			'endsAt' => $promo->getEndsAt()?->format(\DateTimeInterface::ATOM),
		];
	}

	/** @param array<string, mixed> $data */
	private function applyFields(Promotion $promo, array $data): void
	{
		if (is_string($data['name'] ?? null) && '' !== trim($data['name'])) {
			$promo->setName($data['name']);
		}
		if (is_int($data['priority'] ?? null)) {
			$promo->setPriority($data['priority']);
		}
		if (is_bool($data['exclusive'] ?? null)) {
			$promo->setExclusive($data['exclusive']);
		}
		if (is_bool($data['enabled'] ?? null)) {
			$promo->setEnabled($data['enabled']);
		}
		if (is_array($data['rules'] ?? null)) {
			/** @var list<array<string, mixed>> $rules */
			$rules = array_values(array_filter($data['rules'], 'is_array'));
			$promo->setRulesJson($rules);
		}
		if (is_array($data['actions'] ?? null)) {
			/** @var list<array<string, mixed>> $actions */
			$actions = array_values(array_filter($data['actions'], 'is_array'));
			$promo->setActionsJson($actions);
		}
		if (array_key_exists('startsAt', $data)) {
			$promo->setStartsAt(is_string($data['startsAt']) && '' !== $data['startsAt'] ? new \DateTimeImmutable($data['startsAt']) : null);
		}
		if (array_key_exists('endsAt', $data)) {
			$promo->setEndsAt(is_string($data['endsAt']) && '' !== $data['endsAt'] ? new \DateTimeImmutable($data['endsAt']) : null);
		}
	}

	/** @param array<string, mixed> $payload */
	private function validatePromotionPayload(array $payload): void
	{
		$startsAt = null;
		if (isset($payload['startsAt']) && '' !== $payload['startsAt']) {
			if (!is_string($payload['startsAt'])) {
				throw new BadRequestHttpException('startsAt must be an ISO-8601 date string.');
			}
			try {
				$startsAt = new \DateTimeImmutable($payload['startsAt']);
			} catch (\Throwable) {
				throw new BadRequestHttpException('startsAt must be a valid ISO-8601 timestamp.');
			}
		}
		if (isset($payload['endsAt']) && '' !== $payload['endsAt']) {
			if (!is_string($payload['endsAt'])) {
				throw new BadRequestHttpException('endsAt must be an ISO-8601 date string.');
			}
			try {
				$endsAt = new \DateTimeImmutable($payload['endsAt']);
			} catch (\Throwable) {
				throw new BadRequestHttpException('endsAt must be a valid ISO-8601 timestamp.');
			}
			if (null !== $startsAt && $endsAt <= $startsAt) {
				throw new BadRequestHttpException('endsAt must be strictly after startsAt.');
			}
		}
		if (isset($payload['rules']) && !is_array($payload['rules'])) {
			throw new BadRequestHttpException('rules must be an array.');
		}
		if (isset($payload['actions']) && !is_array($payload['actions'])) {
			throw new BadRequestHttpException('actions must be an array.');
		}
	}
}
