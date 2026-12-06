<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Service;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\LogicalObjectTypeInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;

final readonly class CommentPolicyEvaluator
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private CommentSettings $settings,
		private ContentPublishingStateRepository $publishingStates,
	) {
	}

	public function resolveLogicalObjectType(DbObject $object): string
	{
		if ($object instanceof LogicalObjectTypeInterface) {
			return strtolower($object->getLogicalObjectType());
		}

		$type = $object->getType();

		return strtolower(is_string($type) ? $type : '');
	}

	public function areCommentsEnabledForTarget(Site $site, DbObject $target): bool
	{
		if (!$this->activationChecker->isActiveForSite(CommentsBundle::PLUGIN_SLUG, $site)) {
			return false;
		}

		$override = $target->getProperties()->get('comments_enabled')?->getValue();
		if ('disabled' === $override) {
			return false;
		}
		if ('enabled' === $override) {
			return true;
		}

		$config = $this->settings->getForSite($site);
		$allowedTypes = is_array($config['allowedObjectTypes'] ?? null) ? $config['allowedObjectTypes'] : [];

		return in_array($this->resolveLogicalObjectType($target), $allowedTypes, true);
	}

	public function isTargetClosed(Site $site, DbObject $target, ?\DateTimeImmutable $now = null): CommentEligibilityResult
	{
		$manualClosed = $target->getProperties()->get('comments_closed')?->getValue();
		if (true === $manualClosed || '1' === $manualClosed || 1 === $manualClosed) {
			return CommentEligibilityResult::deny('comments_closed', 'Comments are closed for this item.');
		}

		$config = $this->settings->getForSite($site);
		$perObjectDays = $target->getProperties()->get('comments_close_after_days')?->getValue();
		if (is_numeric($perObjectDays)) {
			$closeAfterDays = (int) $perObjectDays > 0 ? (int) $perObjectDays : null;
		} else {
			$closeAfterDays = is_int($config['autoCloseAfterDays'] ?? null) ? $config['autoCloseAfterDays'] : null;
		}

		if (null !== $closeAfterDays && $closeAfterDays > 0) {
			$publishedAt = $this->resolvePublishedAt($target);
			if (null !== $publishedAt) {
				$now ??= new \DateTimeImmutable();
				$deadline = $publishedAt->modify(sprintf('+%d days', $closeAfterDays));
				if ($now > $deadline) {
					return CommentEligibilityResult::deny(
						'comments_auto_closed',
						sprintf('Comments automatically closed %d day(s) after publication.', $closeAfterDays),
					);
				}
			}
		}

		return CommentEligibilityResult::allow();
	}

	public function canPost(
		Site $site,
		DbObject $target,
		?User $user,
		?Comment $parent = null,
		?\DateTimeImmutable $now = null,
	): CommentEligibilityResult {
		if (!$this->areCommentsEnabledForTarget($site, $target)) {
			return CommentEligibilityResult::deny('comments_disabled', 'Comments are not enabled for this item.');
		}

		$closed = $this->isTargetClosed($site, $target, $now);
		if (!$closed->allowed) {
			return $closed;
		}

		$config = $this->settings->getForSite($site);
		if (true === ($config['requireLogin'] ?? false) && null === $user) {
			return CommentEligibilityResult::deny('login_required', 'You must be logged in to post a comment.');
		}

		if (null !== $parent) {
			if (false === ($config['threadingEnabled'] ?? true)) {
				return CommentEligibilityResult::deny('threading_disabled', 'Replies are disabled on this site.');
			}
			if ((int) $parent->getSiteId() !== (int) $site->getId() || $parent->getTargetId() !== (int) $target->getId()) {
				return CommentEligibilityResult::deny('invalid_parent', 'Parent comment does not belong to this item.');
			}
			if (Comment::STATUS_APPROVED !== $parent->getStatus() || $parent->isDeleted()) {
				return CommentEligibilityResult::deny('parent_not_approved', 'You can only reply to an approved comment.');
			}
			$maxDepth = (int) ($config['maxThreadDepth'] ?? 3);
			if ($parent->getDepth() + 1 > $maxDepth) {
				return CommentEligibilityResult::deny('max_depth_exceeded', 'Maximum reply depth has been reached.');
			}
		}

		return CommentEligibilityResult::allow();
	}

	public function canOwnerEdit(Site $site, Comment $comment, ?User $user, ?\DateTimeImmutable $now = null): CommentEligibilityResult
	{
		if ((int) $comment->getSiteId() !== (int) $site->getId()) {
			return CommentEligibilityResult::deny('wrong_site', 'Comment does not belong to this site.');
		}

		if (null === $user || (int) $user->getId() <= 0 || (int) $comment->getCreatorId() !== (int) $user->getId()) {
			return CommentEligibilityResult::deny('not_owner', 'You can only edit your own comments.');
		}

		if ($comment->isDeleted() || in_array($comment->getStatus(), [Comment::STATUS_SPAM, Comment::STATUS_REJECTED], true)) {
			return CommentEligibilityResult::deny('comment_not_editable', 'This comment can no longer be edited.');
		}

		$config = $this->settings->getForSite($site);
		if (false === ($config['allowUserEdit'] ?? false)) {
			return CommentEligibilityResult::deny('edit_disabled', 'Editing comments is disabled.');
		}

		$windowMinutes = (int) ($config['userEditWindowMinutes'] ?? 15);
		$createdAt = $comment->getCreatedDate();
		$now ??= new \DateTimeImmutable();
		if (null !== $createdAt && $now > $createdAt->modify(sprintf('+%d minutes', $windowMinutes))) {
			return CommentEligibilityResult::deny('edit_window_expired', 'The edit window for this comment has expired.');
		}

		return CommentEligibilityResult::allow();
	}

	public function canOwnerDelete(Site $site, Comment $comment, ?User $user): CommentEligibilityResult
	{
		if ((int) $comment->getSiteId() !== (int) $site->getId()) {
			return CommentEligibilityResult::deny('wrong_site', 'Comment does not belong to this site.');
		}

		if (null === $user || (int) $user->getId() <= 0 || (int) $comment->getCreatorId() !== (int) $user->getId()) {
			return CommentEligibilityResult::deny('not_owner', 'You can only delete your own comments.');
		}

		if ($comment->isDeleted()) {
			return CommentEligibilityResult::deny('comment_deleted', 'Comment is already deleted.');
		}

		$config = $this->settings->getForSite($site);
		if (false === ($config['allowUserDelete'] ?? true)) {
			return CommentEligibilityResult::deny('delete_disabled', 'Deleting comments is disabled.');
		}

		return CommentEligibilityResult::allow();
	}

	private function resolvePublishedAt(DbObject $target): ?\DateTimeImmutable
	{
		$targetId = $target->getId();
		if (null !== $targetId) {
			$state = $this->publishingStates->findByObjectId($targetId);
			if (null !== $state && null !== $state->getPublishedAt()) {
				return $state->getPublishedAt();
			}
		}

		return $target->getPublishAt() ?? $target->getCreatedDate();
	}
}
