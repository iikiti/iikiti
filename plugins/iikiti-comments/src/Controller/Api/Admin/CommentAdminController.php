<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Outbound\CommentIntegrationDispatcher;
use iikiti\Extension\Comments\Outbound\CommentNotificationDispatcher;
use iikiti\Extension\Comments\Outbound\CommentWebhookDispatcher;
use iikiti\Extension\Comments\Repository\CommentRepository;
use iikiti\Extension\Comments\Service\CommentSerializer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(CommentsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_USER')]
#[Route('/api/admin/plugins/iikiti-comments/comments')]
final class CommentAdminController extends AppController
{
	public function __construct(
		private readonly SiteRegistry $siteRegistry,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly PermissionChecker $permissionChecker,
		private readonly CommentRepository $comments,
		private readonly CommentSerializer $serializer,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?CommentNotificationDispatcher $notificationDispatcher = null,
		private readonly ?CommentWebhookDispatcher $webhookDispatcher = null,
		private readonly ?CommentIntegrationDispatcher $integrationDispatcher = null,
	) {
	}

	#[Route('', name: 'api_admin_comments_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canModerate($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$result = $this->comments->findForModerationQueue(
			siteId: (int) $site->getId(),
			status: $request->query->getString('status', 'pending'),
			targetId: $request->query->getInt('targetId', 0) ?: null,
			targetType: $request->query->getString('targetType', '') ?: null,
			search: $request->query->getString('search', '') ?: null,
			page: max(1, $request->query->getInt('page', 1)),
			perPage: max(1, min(100, $request->query->getInt('perPage', 25))),
		);

		return $this->json([
			'total' => $result['total'],
			'items' => array_map(
				fn (Comment $comment): array => $this->serializer->serializeAdmin($comment),
				$result['items'],
			),
		]);
	}

	#[Route('/{id<\d+>}/transition', name: 'api_admin_comments_transition', methods: ['POST'])]
	public function transition(int $id, Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canModerate($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$comment = $this->comments->findForSiteUnfiltered((int) $site->getId(), $id);
		if (null === $comment) {
			return $this->json(['error' => 'Comment not found.'], 404);
		}

		$payload = json_decode($request->getContent(), true);
		$transition = is_array($payload) && is_string($payload['transition'] ?? null) ? $payload['transition'] : '';
		$targetStatus = $this->mapTransitionToStatus($transition);
		if (null === $targetStatus) {
			return $this->json(['error' => 'Invalid transition.'], 422);
		}

		$this->applyModerationStatus($site, $comment, $targetStatus);
		$this->entityManager->flush();

		return $this->json([
			'ok' => true,
			'comment' => $this->serializer->serializeAdmin($comment),
		]);
	}

	#[Route('/bulk', name: 'api_admin_comments_bulk', methods: ['POST'])]
	public function bulk(Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canModerate($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$payload = json_decode($request->getContent(), true);
		$ids = is_array($payload['ids'] ?? null) ? $payload['ids'] : [];
		$action = is_string($payload['action'] ?? null) ? $payload['action'] : '';

		if ([] === $ids || count($ids) > 100 || !in_array($action, ['approve', 'reject', 'mark_spam', 'restore_pending', 'delete'], true)) {
			return $this->json(['error' => 'Invalid bulk action payload (max 100 items).'], 422);
		}

		$processed = 0;
		$siteId = (int) $site->getId();
		foreach ($ids as $rawId) {
			if (!is_numeric($rawId) || (int) $rawId <= 0) {
				continue;
			}
			$comment = $this->comments->findForSiteUnfiltered($siteId, (int) $rawId);
			if (null === $comment) {
				continue;
			}
			if ('delete' === $action) {
				$comment->markDeleted();
				$this->entityManager->persist($comment);
				$this->webhookDispatcher?->dispatch($site, $comment, 'comment.deleted');
			} else {
				$status = $this->mapTransitionToStatus($action);
				if (null !== $status) {
					$this->applyModerationStatus($site, $comment, $status);
				}
			}
			++$processed;
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Bulk moderation action "%s" applied to %d comment(s)', $action, $processed),
			action: 'comment_bulk_moderated',
			objectType: 'comment',
			details: ['bulkAction' => $action, 'count' => $processed],
			siteId: $siteId,
		);

		return $this->json(['ok' => true, 'processed' => $processed]);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_comments_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canModerate($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$comment = $this->comments->findForSiteUnfiltered((int) $site->getId(), $id);
		if (null === $comment) {
			return $this->json(['error' => 'Comment not found.'], 404);
		}

		$beforeStatus = $comment->getStatus();
		$comment->markDeleted();
		$this->entityManager->persist($comment);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Comment #%d deleted by moderator', $id),
			action: 'comment_deleted',
			objectType: 'comment',
			objectId: $comment->getId(),
			beforeState: ['status' => $beforeStatus],
			afterState: ['status' => Comment::STATUS_DELETED],
			siteId: (int) $site->getId(),
		);

		$this->webhookDispatcher?->dispatch($site, $comment, 'comment.deleted');

		return $this->json(['ok' => true]);
	}

	private function canModerate(Site $site): bool
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return false;
		}

		if ($this->siteAccessPolicy->canManageSite($user, $site, [
			CommentsBundle::ROLE_COMMENT_MODERATOR,
			'ROLE_EDITOR',
			'ROLE_SITE_MANAGER',
			'ROLE_ADMIN',
			'ROLE_SYSTEM',
		])) {
			return true;
		}

		return $this->permissionChecker->canAccess($user, 'comment', 'moderate');
	}

	private function mapTransitionToStatus(string $transition): ?string
	{
		return match ($transition) {
			'approve' => Comment::STATUS_APPROVED,
			'reject' => Comment::STATUS_REJECTED,
			'mark_spam' => Comment::STATUS_SPAM,
			'restore_pending' => Comment::STATUS_PENDING,
			default => null,
		};
	}

	private function applyModerationStatus(Site $site, Comment $comment, string $targetStatus): void
	{
		$beforeStatus = $comment->getStatus();
		if ($beforeStatus === $targetStatus) {
			return;
		}

		$comment->setStatus($targetStatus);
		$this->entityManager->persist($comment);

		$auditAction = match ($targetStatus) {
			Comment::STATUS_APPROVED => 'comment_approved',
			Comment::STATUS_REJECTED => 'comment_rejected',
			Comment::STATUS_SPAM => 'comment_marked_spam',
			default => 'comment_restored',
		};

		$this->auditRecorder->record(
			summary: sprintf('Comment #%d moderated from %s to %s', (int) $comment->getId(), $beforeStatus, $targetStatus),
			action: $auditAction,
			objectType: 'comment',
			objectId: $comment->getId(),
			beforeState: ['status' => $beforeStatus],
			afterState: ['status' => $targetStatus],
			siteId: (int) $site->getId(),
			flush: false,
		);

		$eventType = match ($targetStatus) {
			Comment::STATUS_APPROVED => 'comment.approved',
			Comment::STATUS_REJECTED => 'comment.rejected',
			Comment::STATUS_SPAM => 'comment.marked_spam',
			default => 'comment.pending',
		};

		$this->webhookDispatcher?->dispatch($site, $comment, $eventType);
		$this->notificationDispatcher?->dispatch($site, $comment, $eventType);
		if (Comment::STATUS_APPROVED === $targetStatus && null !== $comment->getParentId()) {
			$this->notificationDispatcher?->dispatch($site, $comment, 'comment.reply_created');
		}
		$this->integrationDispatcher?->dispatch($site, $comment, $eventType);
	}
}
