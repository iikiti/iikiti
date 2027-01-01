<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Outbound\CommentWebhookDispatcher;
use iikiti\Extension\Comments\Repository\CommentRepository;
use iikiti\Extension\Comments\Sanitize\CommentHtmlSanitizer;
use iikiti\Extension\Comments\Service\CommentFormSpecFactory;
use iikiti\Extension\Comments\Service\CommentPolicyEvaluator;
use iikiti\Extension\Comments\Service\CommentSerializer;
use iikiti\Extension\Comments\Service\CommentSettings;
use iikiti\Extension\Comments\Service\CommentSubmissionService;
use iikiti\Extension\Forms\Service\FormRuntimeService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[RequiresPlugin(CommentsBundle::PLUGIN_SLUG)]
#[Route('/api/comments')]
final class CommentPublicController extends AppController
{
	public function __construct(
		private readonly SiteRegistry $siteRegistry,
		private readonly ContentObjectAccessGuard $accessGuard,
		private readonly CommentRepository $comments,
		private readonly CommentSettings $settings,
		private readonly CommentPolicyEvaluator $policyEvaluator,
		private readonly CommentFormSpecFactory $formSpecFactory,
		private readonly FormRuntimeService $formRuntime,
		private readonly CommentSubmissionService $submissionService,
		private readonly CommentSerializer $serializer,
		private readonly CommentHtmlSanitizer $sanitizer,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?CommentWebhookDispatcher $webhookDispatcher = null,
	) {
	}

	#[Route('/target/{targetId<\d+>}', name: 'api_comments_list', methods: ['GET'])]
	public function list(int $targetId, Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site) {
			return $this->json(['error' => 'Site context unavailable.'], 404);
		}

		$target = $this->resolveViewableTarget($site, $targetId);
		if (null === $target) {
			return $this->json(['error' => 'Target object not found.'], 404);
		}

		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;
		$siteId = (int) $site->getId();

		$page = max(1, $request->query->getInt('page', 1));
		$perPage = max(1, min(100, $request->query->getInt('perPage', 25)));
		$sort = $request->query->getString('sort', 'asc');

		$roots = $this->comments->findApprovedRootsForTarget($siteId, $targetId, $page, $perPage, $sort);
		$rootIds = array_values(array_filter(array_map(static fn (Comment $c): int => (int) $c->getId(), $roots)));
		$replies = $this->comments->findApprovedRepliesByRootIds($siteId, $rootIds);
		$totalCount = $this->comments->countApprovedForTarget($siteId, $targetId);

		$config = $this->settings->getForSite($site);
		$postEligibility = $this->policyEvaluator->canPost($site, $target, $viewer);
		$closedState = $this->policyEvaluator->isTargetClosed($site, $target);

		$items = [];
		foreach ($roots as $root) {
			$items[] = $this->serializer->serializePublic($root, $viewer);
		}
		foreach ($replies as $reply) {
			$items[] = $this->serializer->serializePublic($reply, $viewer);
		}

		return $this->json([
			'targetId' => $targetId,
			'count' => $totalCount,
			'page' => $page,
			'perPage' => $perPage,
			'policy' => [
				'enabled' => $this->policyEvaluator->areCommentsEnabledForTarget($site, $target),
				'canPost' => $postEligibility->allowed,
				'reasonCode' => $postEligibility->reasonCode,
				'message' => $postEligibility->message,
				'requireLogin' => (bool) ($config['requireLogin'] ?? false),
				'closed' => !$closedState->allowed,
				'closeReason' => $closedState->message,
				'threadingEnabled' => (bool) ($config['threadingEnabled'] ?? true),
				'maxThreadDepth' => (int) ($config['maxThreadDepth'] ?? 3),
				'allowUserEdit' => (bool) ($config['allowUserEdit'] ?? false),
				'allowUserDelete' => (bool) ($config['allowUserDelete'] ?? true),
			],
			'items' => $items,
		]);
	}

	#[Route('/bootstrap/{targetId<\d+>}', name: 'api_comments_bootstrap', methods: ['GET'])]
	public function bootstrap(int $targetId): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site) {
			return $this->json(['error' => 'Site context unavailable.'], 404);
		}

		$target = $this->resolveViewableTarget($site, $targetId);
		if (null === $target) {
			return $this->json(['error' => 'Target object not found.'], 404);
		}

		if (!$this->policyEvaluator->areCommentsEnabledForTarget($site, $target)) {
			return $this->json(['error' => 'Comments are not enabled for this item.'], 403);
		}

		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;
		$spec = $this->formSpecFactory->createForTarget($site, $targetId, $viewer);
		$payload = $this->formRuntime->buildBootstrap($spec);

		$response = $this->json($payload);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}

	#[Route('/target/{targetId<\d+>}', name: 'api_comments_submit', methods: ['POST'])]
	public function submit(int $targetId, Request $request): JsonResponse
	{
		$secFetchSite = strtolower(trim($request->headers->get('Sec-Fetch-Site', '')));
		if ('' !== $secFetchSite && !in_array($secFetchSite, ['same-origin', 'same-site', 'none'], true)) {
			return $this->json(['error' => 'Cross-site requests are forbidden.'], 403);
		}
		$origin = trim($request->headers->get('Origin', ''));
		if ('' !== $origin && 0 !== strcasecmp(rtrim($origin, '/'), rtrim($request->getSchemeAndHttpHost(), '/'))) {
			return $this->json(['error' => 'Cross-origin requests are forbidden.'], 403);
		}

		$site = $this->siteRegistry->getCurrent();
		if (null === $site) {
			return $this->json(['error' => 'Site context unavailable.'], 404);
		}

		$target = $this->resolveViewableTarget($site, $targetId);
		if (null === $target) {
			return $this->json(['error' => 'Target object not found.'], 404);
		}

		$rawInput = $this->extractRequestPayload($request);
		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;

		$result = $this->submissionService->submit($site, $target, $request, $rawInput, $viewer);
		if (!$result['ok']) {
			return $this->json([
				'ok' => false,
				'error' => $result['error'] ?? 'Unable to submit comment.',
				'errors' => $result['errors'] ?? [],
			], $result['httpStatus']);
		}

		if (true === ($result['silentReject'] ?? false)) {
			return $this->json([
				'ok' => true,
				'status' => Comment::STATUS_PENDING,
				'message' => 'Thank you. Your comment has been received.',
			], 200);
		}

		$comment = $result['comment'] ?? null;
		if (!$comment instanceof Comment) {
			return $this->json(['ok' => true], 201);
		}

		return $this->json([
			'ok' => true,
			'status' => $comment->getStatus(),
			'comment' => $this->serializer->serializePublic($comment, $viewer),
			'message' => Comment::STATUS_APPROVED === $comment->getStatus() ?
				'Your comment has been published.' :
				'Your comment has been submitted and is awaiting moderation.',
		], 201);
	}

	#[Route('/{id<\d+>}', name: 'api_comments_owner_edit', methods: ['PATCH'])]
	public function edit(int $id, Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site) {
			return $this->json(['error' => 'Site context unavailable.'], 404);
		}

		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;
		$siteId = (int) $site->getId();

		$comment = $this->comments->findForSiteUnfiltered($siteId, $id);
		if (null === $comment) {
			return $this->json(['error' => 'Comment not found.'], 404);
		}

		$eligibility = $this->policyEvaluator->canOwnerEdit($site, $comment, $viewer);
		if (!$eligibility->allowed) {
			return $this->json(['error' => $eligibility->message ?? 'Cannot edit comment.'], 403);
		}

		$payload = $this->extractRequestPayload($request);
		$rawBody = (string) ($payload['body'] ?? '');
		if (strlen($rawBody) > 50_000) {
			return $this->json(['error' => 'Comment payload is too large.'], 422);
		}
		$sanitized = $this->sanitizer->sanitize($rawBody);
		if ('' === $sanitized['text']) {
			return $this->json(['error' => 'Comment body cannot be empty.'], 422);
		}

		$config = $this->settings->getForSite($site);
		$maxBodyLength = (int) ($config['maxBodyLength'] ?? 5000);
		if (mb_strlen($sanitized['text']) > $maxBodyLength) {
			return $this->json(['error' => sprintf('Comment exceeds maximum length of %d characters.', $maxBodyLength)], 422);
		}

		$beforeStatus = $comment->getStatus();
		$comment->setBodyHtml($sanitized['html']);
		$comment->setBodyText($sanitized['text']);
		$comment->setEditedAt(new \DateTimeImmutable());

		if (true === ($config['remoderateOnEdit'] ?? true) && Comment::STATUS_APPROVED === $beforeStatus) {
			$comment->setStatus(Comment::STATUS_PENDING);
		}

		$this->entityManager->persist($comment);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Comment #%d edited by owner', $id),
			action: 'comment_edited',
			objectType: 'comment',
			objectId: $comment->getId(),
			beforeState: ['status' => $beforeStatus],
			afterState: ['status' => $comment->getStatus()],
			siteId: $siteId,
		);

		$this->webhookDispatcher?->dispatch($site, $comment, 'comment.edited');
		if (Comment::STATUS_PENDING === $comment->getStatus() && Comment::STATUS_APPROVED === $beforeStatus) {
			$this->webhookDispatcher?->dispatch($site, $comment, 'comment.pending');
		}

		return $this->json([
			'ok' => true,
			'status' => $comment->getStatus(),
			'comment' => $this->serializer->serializePublic($comment, $viewer),
		]);
	}

	#[Route('/{id<\d+>}', name: 'api_comments_owner_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site) {
			return $this->json(['error' => 'Site context unavailable.'], 404);
		}

		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;
		$siteId = (int) $site->getId();

		$comment = $this->comments->findForSiteUnfiltered($siteId, $id);
		if (null === $comment) {
			return $this->json(['error' => 'Comment not found.'], 404);
		}

		$eligibility = $this->policyEvaluator->canOwnerDelete($site, $comment, $viewer);
		if (!$eligibility->allowed) {
			return $this->json(['error' => $eligibility->message ?? 'Cannot delete comment.'], 403);
		}

		$beforeStatus = $comment->getStatus();
		$comment->markDeleted();
		$this->entityManager->persist($comment);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Comment #%d deleted by owner', $id),
			action: 'comment_deleted',
			objectType: 'comment',
			objectId: $comment->getId(),
			beforeState: ['status' => $beforeStatus],
			afterState: ['status' => Comment::STATUS_DELETED],
			siteId: $siteId,
		);

		$this->webhookDispatcher?->dispatch($site, $comment, 'comment.deleted');

		return $this->json(['ok' => true]);
	}

	private function resolveViewableTarget(Site $site, int $targetId): ?DbObject
	{
		$target = $this->entityManager->find(DbObject::class, $targetId);
		if (!$target instanceof DbObject) {
			return null;
		}
		if ((int) $target->getSiteId() !== (int) $site->getId()) {
			return null;
		}

		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;
		$this->accessGuard->assertCanViewOrNotFound($viewer, $target, $site);

		return $target;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function extractRequestPayload(Request $request): array
	{
		$contentType = (string) $request->headers->get('Content-Type', '');
		if (str_contains(strtolower($contentType), 'application/json')) {
			$decoded = json_decode($request->getContent(), true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		return $request->request->all();
	}
}
