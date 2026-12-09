<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Release;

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
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Repository\RedirectRuleRepository;
use iikiti\Extension\Redirects\Service\RedirectRuleCache;
use iikiti\Extension\Redirects\Service\RedirectSettings;
use iikiti\Extension\Redirects\Service\RedirectValidator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Release adapter for {@see RedirectRule} in `iikiti-redirects`.
 */
final readonly class RedirectRuleReleaseAdapter implements ReleaseItemAdapterInterface
{
	public const ADAPTER_KEY = 'redirect_rule';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private RedirectRuleRepository $rules,
		private RedirectRuleCache $ruleCache,
		private RedirectValidator $validator,
		private RedirectSettings $settings,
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
		return ['redirect_rule', 'redirect'];
	}

	#[\Override]
	public function getExecutionPriority(): int
	{
		return 50;
	}

	#[\Override]
	public function isAvailableForSite(Site $site): bool
	{
		return $this->activationChecker->isActiveForSite(RedirectSettings::PLUGIN_SLUG, $site);
	}

	#[\Override]
	public function authorizeItem(User $actor, Site $site, string $targetType, ?int $targetId, string $operation, string $action = 'write'): void
	{
		if (!$this->permissionChecker->canAccess($actor, 'Site', 'write')) {
			throw new AccessDeniedHttpException('You do not have permission to manage Redirect Rules in this release.');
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
			throw new BadRequestHttpException('Redirect rules support create, update, enable, disable, or delete operations.');
		}
		if (ContentReleaseItem::OP_CREATE !== $input->operation && (null === $input->targetId || $input->targetId <= 0)) {
			throw new BadRequestHttpException('targetId is required for redirect rule update/enable/disable/delete.');
		}
		$payload = $input->stagedPayload ?? [];
		if (in_array($input->operation, [ContentReleaseItem::OP_CREATE, ContentReleaseItem::OP_UPDATE], true)) {
			$allowExternal = $this->settings->forSite($site)['allow_external_targets'];
			try {
				$payload = $this->validator->validateRuleInput(
					(int) $site->getId(),
					$payload,
					$allowExternal,
					ContentReleaseItem::OP_UPDATE === $input->operation ? $input->targetId : null,
				);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestHttpException($e->getMessage(), $e);
			}
		}

		return new NormalizedReleaseItem(
			adapterKey: self::ADAPTER_KEY,
			targetType: 'redirect_rule',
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
		$rule = $this->findInSite($targetId, $site);
		if (null === $rule) {
			return new ReleaseItemBaseline(null, null);
		}

		return new ReleaseItemBaseline(null, $this->hashRule($rule));
	}

	#[\Override]
	public function detectConflict(Site $site, ContentReleaseItem $item): ?ReleaseItemConflict
	{
		$targetId = $item->getTargetId();
		if (ContentReleaseItem::OP_CREATE === $item->getOperation() || null === $targetId) {
			return null;
		}
		$rule = $this->findInSite($targetId, $site);
		if (null === $rule) {
			return new ReleaseItemConflict($item->getId() ?? 0, self::ADAPTER_KEY, 'redirect_rule', $targetId, ReleaseItemConflict::CODE_TARGET_MISSING, sprintf('Redirect rule #%d no longer exists.', $targetId));
		}
		if (null !== $item->getBaselineHash() && $this->hashRule($rule) !== $item->getBaselineHash()) {
			return new ReleaseItemConflict($item->getId() ?? 0, self::ADAPTER_KEY, 'redirect_rule', $targetId, ReleaseItemConflict::CODE_LIVE_DIVERGED, sprintf('Redirect rule #%d changed after it was staged.', $targetId));
		}

		return null;
	}

	#[\Override]
	public function describeDiff(Site $site, ContentReleaseItem $item): array
	{
		$targetId = $item->getTargetId();
		$rule = null !== $targetId ? $this->findInSite($targetId, $site) : null;

		return [
			'adapterKey' => self::ADAPTER_KEY,
			'targetType' => 'redirect_rule',
			'targetId' => $targetId,
			'title' => $rule?->getSourcePattern() ?? (is_string($item->getStagedPayload()['sourcePattern'] ?? null) ? $item->getStagedPayload()['sourcePattern'] : null),
			'operation' => $item->getOperation(),
			'before' => $rule?->toArray(),
			'after' => $item->getStagedPayload(),
		];
	}

	#[\Override]
	public function applyPublish(Site $site, ContentReleaseItem $item, ReleaseExecutionContext $ctx): array
	{
		$payload = $item->getStagedPayload() ?? [];
		$op = $item->getOperation();

		if (ContentReleaseItem::OP_CREATE === $op) {
			$rule = new RedirectRule(
				(int) $site->getId(),
				is_string($payload['matchType'] ?? null) ? $payload['matchType'] : RedirectRule::MATCH_EXACT,
				(string) ($payload['sourcePattern'] ?? '/'),
				is_string($payload['targetUrl'] ?? null) ? $payload['targetUrl'] : null,
				is_int($payload['statusCode'] ?? null) ? $payload['statusCode'] : 301,
			);
			$this->applyFields($rule, $payload);
			$rule->setCreatedBy(null !== $ctx->actor?->getId() ? (int) $ctx->actor->getId() : null);
			$this->entityManager->persist($rule);
			$this->entityManager->flush();
			$item->setTargetId($rule->getId());

			return ['existed' => false, 'createdId' => $rule->getId(), 'postPublishHash' => $this->hashRule($rule)];
		}

		$targetId = $item->getTargetId();
		$rule = null !== $targetId ? $this->findInSite($targetId, $site) : null;
		if (null === $rule) {
			throw new NotFoundHttpException(sprintf('Redirect rule #%d not found.', (int) $targetId));
		}

		$snapshot = ['existed' => true, 'rule' => $rule->toArray()];

		match ($op) {
			ContentReleaseItem::OP_ENABLE => $rule->setEnabled(true),
			ContentReleaseItem::OP_DISABLE => $rule->setEnabled(false),
			ContentReleaseItem::OP_UPDATE => $this->applyFields($rule, $payload),
			ContentReleaseItem::OP_DELETE => $this->entityManager->remove($rule),
			default => null,
		};
		$this->entityManager->flush();
		if (ContentReleaseItem::OP_DELETE !== $op) {
			$snapshot['postPublishHash'] = $this->hashRule($rule);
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
				$rule = $this->findInSite($targetId, $site);
				if (null !== $rule) {
					$this->entityManager->remove($rule);
					$this->entityManager->flush();
				}
			}

			return;
		}

		$data = is_array($snapshot['rule'] ?? null) ? $snapshot['rule'] : [];
		$rule = null !== $targetId ? $this->findInSite($targetId, $site) : null;
		if (null === $rule) {
			$rule = new RedirectRule(
				(int) $site->getId(),
				is_string($data['matchType'] ?? null) ? $data['matchType'] : RedirectRule::MATCH_EXACT,
				(string) ($data['sourcePattern'] ?? '/'),
				is_string($data['targetUrl'] ?? null) ? $data['targetUrl'] : null,
				is_int($data['statusCode'] ?? null) ? $data['statusCode'] : 301,
			);
			$this->entityManager->persist($rule);
		}
		$this->applyFields($rule, $data);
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
		$rule = $this->findInSite($targetId, $site);
		if (null === $rule || $this->hashRule($rule) !== $expectedHash) {
			return new ReleaseItemConflict(
				$item->getId() ?? 0,
				self::ADAPTER_KEY,
				'redirect_rule',
				$targetId,
				ReleaseItemConflict::CODE_POST_RELEASE_DIVERGED,
				sprintf('Redirect rule #%d was modified after this release published it.', $targetId),
			);
		}

		return null;
	}

	#[\Override]
	public function afterCommit(Site $site, ContentReleaseItem $item, string $phase, ReleaseExecutionContext $ctx): void
	{
		$this->ruleCache->invalidateSite((int) $site->getId());
	}

	#[\Override]
	public function buildPreviewOverlay(Site $site, ContentReleaseItem $item, ReleasePreviewOverlayBag $bag): void
	{
		$bag->addRedirectRuleOperation([
			'operation' => $item->getOperation(),
			'targetId' => $item->getTargetId(),
			'payload' => $item->getStagedPayload() ?? [],
		]);
	}

	private function findInSite(int $id, Site $site): ?RedirectRule
	{
		$rule = $this->rules->find($id);
		if (!$rule instanceof RedirectRule || $rule->getSiteId() !== (int) $site->getId()) {
			return null;
		}

		return $rule;
	}

	private function hashRule(RedirectRule $rule): string
	{
		$data = $rule->toArray();
		unset($data['hitCount'], $data['lastHitAt'], $data['createdAt'], $data['updatedAt']);

		return hash('sha256', json_encode($data, \JSON_THROW_ON_ERROR));
	}

	/** @param array<string, mixed> $data */
	private function applyFields(RedirectRule $rule, array $data): void
	{
		if (is_string($data['matchType'] ?? null) && in_array($data['matchType'], RedirectRule::VALID_MATCH_TYPES, true)) {
			$rule->setMatchType($data['matchType']);
		}
		if (is_string($data['sourcePattern'] ?? null) && '' !== trim($data['sourcePattern'])) {
			$rule->setSourcePattern(trim($data['sourcePattern']));
		}
		if (array_key_exists('targetUrl', $data)) {
			$rule->setTargetUrl(is_string($data['targetUrl']) ? $data['targetUrl'] : null);
		}
		if (is_int($data['statusCode'] ?? null) && in_array($data['statusCode'], RedirectRule::VALID_STATUS_CODES, true)) {
			$rule->setStatusCode($data['statusCode']);
		}
		if (is_bool($data['preserveQueryString'] ?? null)) {
			$rule->setPreserveQueryString($data['preserveQueryString']);
		}
		if (is_bool($data['enabled'] ?? null)) {
			$rule->setEnabled($data['enabled']);
		}
		if (is_int($data['priority'] ?? null)) {
			$rule->setPriority($data['priority']);
		}
		if (array_key_exists('notes', $data)) {
			$rule->setNotes(is_string($data['notes']) ? $data['notes'] : null);
		}
	}
}
