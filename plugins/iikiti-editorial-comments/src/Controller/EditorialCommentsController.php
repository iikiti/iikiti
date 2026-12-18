<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Entity\EditorialComment;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentThread;
use iikiti\Extension\EditorialComments\Security\EditorialCommentAccessPolicy;
use iikiti\Extension\EditorialComments\Service\EditorialCommentService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EditorialCommentsBundle::PLUGIN_SLUG)]
#[Route('/api/editor/editorial-comments', name: 'api_editor_editorial_comments_')]
final class EditorialCommentsController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly EditorialCommentAccessPolicy $accessPolicy,
		private readonly EditorialCommentService $commentService,
		private readonly ProfilerTimer $profilerTimer,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/mentionable-users', name: 'mentionable_users', methods: ['GET'], priority: 10)]
	public function mentionableUsers(Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		try {
			$this->accessPolicy->assertCanSearchMentionableUsers($user, $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		$query = $request->query->getString('q', '');
		$users = $this->profilerTimer->measure(
			'iikiti.editorial_comments.mentionable_users',
			fn (): array => $this->commentService->searchMentionableUsers($site, $query, 20),
			'editorial_comments',
		);

		return $this->json(['users' => $users]);
	}

	#[Route('/{contextType}/{contextId}', name: 'list', methods: ['GET'], requirements: ['contextId' => '\d+'])]
	public function list(string $contextType, int $contextId, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		try {
			$normalizedType = $this->accessPolicy->assertValidContextType($contextType);
			$this->accessPolicy->assertCanReviewTarget($user, $normalizedType, $contextId, $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		$status = $request->query->get('status');
		$blockId = $request->query->get('blockId');
		$locale = $request->query->get('locale');

		$payload = $this->profilerTimer->measure(
			'iikiti.editorial_comments.list',
			fn (): array => $this->commentService->listThreads(
				$site,
				$normalizedType,
				$contextId,
				is_string($status) && '' !== $status ? $status : null,
				is_string($blockId) && '' !== $blockId ? $blockId : null,
				is_string($locale) && '' !== $locale ? $locale : null,
			),
			'editorial_comments',
		);

		return $this->json($payload);
	}

	#[Route('/{contextType}/{contextId}/threads', name: 'create_thread', methods: ['POST'], requirements: ['contextId' => '\d+'])]
	public function createThread(string $contextType, int $contextId, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		try {
			$normalizedType = $this->accessPolicy->assertValidContextType($contextType);
			$this->accessPolicy->assertCanReviewTarget($user, $normalizedType, $contextId, $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		$data = $this->decodeJson($request);
		try {
			$thread = $this->profilerTimer->measure(
				'iikiti.editorial_comments.create_thread',
				fn (): array => $this->commentService->createThread(
					$site,
					$user,
					$normalizedType,
					$contextId,
					is_string($data['body'] ?? null) ? $data['body'] : '',
					is_string($data['blockId'] ?? null) ? $data['blockId'] : null,
					is_string($data['blockLabelSnapshot'] ?? null) ? $data['blockLabelSnapshot'] : null,
					is_string($data['contentLocale'] ?? null) ? $data['contentLocale'] : null,
				),
				'editorial_comments',
			);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->json(['thread' => $thread], Response::HTTP_CREATED);
	}

	#[Route('/threads/{threadId}/replies', name: 'create_reply', methods: ['POST'], requirements: ['threadId' => '\d+'])]
	public function createReply(int $threadId, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		$thread = $this->entityManager->find(EditorialCommentThread::class, $threadId);
		if (!$thread instanceof EditorialCommentThread || $thread->getSiteId() !== (int) ($site->getId() ?? 0)) {
			return $this->json(['error' => 'Editorial comment thread not found.'], Response::HTTP_NOT_FOUND);
		}
		try {
			$this->accessPolicy->assertCanReviewTarget($user, $thread->getContextType(), $thread->getContextId(), $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		$data = $this->decodeJson($request);
		try {
			$comment = $this->commentService->addReply(
				$site,
				$user,
				$thread,
				is_string($data['body'] ?? null) ? $data['body'] : '',
			);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->json(['comment' => $comment], Response::HTTP_CREATED);
	}

	#[Route('/comments/{commentId}', name: 'edit_comment', methods: ['PATCH'], requirements: ['commentId' => '\d+'])]
	public function editComment(int $commentId, Request $request): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		$comment = $this->entityManager->find(EditorialComment::class, $commentId);
		if (!$comment instanceof EditorialComment || $comment->getSiteId() !== (int) ($site->getId() ?? 0)) {
			return $this->json(['error' => 'Editorial comment not found.'], Response::HTTP_NOT_FOUND);
		}
		try {
			$thread = $comment->getThread();
			$this->accessPolicy->assertCanReviewTarget($user, $thread->getContextType(), $thread->getContextId(), $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}
		if (!$this->accessPolicy->canMutateComment($user, $comment, $site)) {
			return $this->json(['error' => 'You can only edit your own comments.'], Response::HTTP_FORBIDDEN);
		}
		if ($comment->isDeleted()) {
			return $this->json(['error' => 'Deleted comments cannot be edited.'], Response::HTTP_CONFLICT);
		}

		$data = $this->decodeJson($request);
		try {
			$serialized = $this->commentService->editComment(
				$site,
				$user,
				$comment,
				is_string($data['body'] ?? null) ? $data['body'] : '',
			);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->json(['comment' => $serialized]);
	}

	#[Route('/comments/{commentId}', name: 'delete_comment', methods: ['DELETE'], requirements: ['commentId' => '\d+'])]
	public function deleteComment(int $commentId): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		$comment = $this->entityManager->find(EditorialComment::class, $commentId);
		if (!$comment instanceof EditorialComment || $comment->getSiteId() !== (int) ($site->getId() ?? 0)) {
			return $this->json(['error' => 'Editorial comment not found.'], Response::HTTP_NOT_FOUND);
		}
		try {
			$thread = $comment->getThread();
			$this->accessPolicy->assertCanReviewTarget($user, $thread->getContextType(), $thread->getContextId(), $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}
		if (!$this->accessPolicy->canMutateComment($user, $comment, $site)) {
			return $this->json(['error' => 'You can only delete your own comments.'], Response::HTTP_FORBIDDEN);
		}

		$this->commentService->deleteComment($site, $user, $comment);

		return $this->json(['deleted' => true]);
	}

	#[Route('/threads/{threadId}/resolve', name: 'resolve_thread', methods: ['POST'], requirements: ['threadId' => '\d+'])]
	public function resolveThread(int $threadId): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		$thread = $this->entityManager->find(EditorialCommentThread::class, $threadId);
		if (!$thread instanceof EditorialCommentThread || $thread->getSiteId() !== (int) ($site->getId() ?? 0)) {
			return $this->json(['error' => 'Editorial comment thread not found.'], Response::HTTP_NOT_FOUND);
		}
		try {
			$this->accessPolicy->assertCanReviewTarget($user, $thread->getContextType(), $thread->getContextId(), $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		return $this->json(['thread' => $this->commentService->resolveThread($site, $user, $thread)]);
	}

	#[Route('/threads/{threadId}/reopen', name: 'reopen_thread', methods: ['POST'], requirements: ['threadId' => '\d+'])]
	public function reopenThread(int $threadId): JsonResponse
	{
		$user = $this->requireUser();
		$site = $this->requireSite();
		if (null === $user || null === $site) {
			return $this->json(['error' => 'Authentication and site context required.'], Response::HTTP_FORBIDDEN);
		}
		$thread = $this->entityManager->find(EditorialCommentThread::class, $threadId);
		if (!$thread instanceof EditorialCommentThread || $thread->getSiteId() !== (int) ($site->getId() ?? 0)) {
			return $this->json(['error' => 'Editorial comment thread not found.'], Response::HTTP_NOT_FOUND);
		}
		try {
			$this->accessPolicy->assertCanReviewTarget($user, $thread->getContextType(), $thread->getContextId(), $site);
		} catch (NotFoundHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
		}

		return $this->json(['thread' => $this->commentService->reopenThread($site, $user, $thread)]);
	}

	private function requireUser(): ?User
	{
		$user = $this->getUser();

		return $user instanceof User ? $user : null;
	}

	private function requireSite(): ?Site
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();

		return null !== $site->getId() ? $site : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : [];
	}
}
