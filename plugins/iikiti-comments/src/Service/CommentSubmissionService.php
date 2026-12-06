<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Workflow\Runtime\WorkflowInstanceManagerInterface;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Entity\Comment;
use iikiti\Extension\Comments\Outbound\CommentIntegrationDispatcher;
use iikiti\Extension\Comments\Outbound\CommentNotificationDispatcher;
use iikiti\Extension\Comments\Outbound\CommentWebhookDispatcher;
use iikiti\Extension\Comments\Repository\CommentRepository;
use iikiti\Extension\Comments\Sanitize\CommentHtmlSanitizer;
use iikiti\Extension\Forms\Service\FormRuntimeService;
use Symfony\Component\HttpFoundation\Request;

final readonly class CommentSubmissionService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private CommentRepository $comments,
		private CommentSettings $settings,
		private CommentPolicyEvaluator $policyEvaluator,
		private CommentFormSpecFactory $formSpecFactory,
		private FormRuntimeService $formRuntime,
		private CommentHtmlSanitizer $sanitizer,
		private PermissionChecker $permissionChecker,
		private SiteAccessPolicy $siteAccessPolicy,
		private AuditRecorder $auditRecorder,
		private ?WorkflowInstanceManagerInterface $workflowInstances = null,
		private ?CommentNotificationDispatcher $notificationDispatcher = null,
		private ?CommentWebhookDispatcher $webhookDispatcher = null,
		private ?CommentIntegrationDispatcher $integrationDispatcher = null,
	) {
	}

	/**
	 * @param array<string, mixed> $rawInput
	 *
	 * @return array{
	 *     ok: bool,
	 *     httpStatus: int,
	 *     comment?: Comment,
	 *     silentReject?: bool,
	 *     error?: string,
	 *     errors?: array<string, list<string>>
	 * }
	 */
	public function submit(
		Site $site,
		DbObject $target,
		Request $request,
		array $rawInput,
		?User $user = null,
		bool $bypassTimeTrap = false,
	): array {
		$siteId = (int) $site->getId();
		$targetId = (int) $target->getId();

		$parent = null;
		$rawParentId = $rawInput['parent_id'] ?? null;
		if (is_numeric($rawParentId) && (int) $rawParentId > 0) {
			$parent = $this->comments->findForSiteUnfiltered($siteId, (int) $rawParentId);
			if (null === $parent) {
				return [
					'ok' => false,
					'httpStatus' => 422,
					'error' => 'Parent comment not found.',
				];
			}
		}

		$eligibility = $this->policyEvaluator->canPost($site, $target, $user, $parent);
		if (!$eligibility->allowed) {
			return [
				'ok' => false,
				'httpStatus' => 'login_required' === $eligibility->reasonCode ? 401 : 403,
				'error' => $eligibility->message ?? 'Commenting is not allowed.',
			];
		}

		$spec = $this->formSpecFactory->createForTarget($site, $targetId, $user);
		if ($bypassTimeTrap) {
			$spamConfig = $spec->spamConfig;
			$spamConfig['timeTrapEnabled'] = false;
			$spec = new \iikiti\CMS\Forms\Programmatic\FormSpec(
				siteId: $spec->siteId,
				slug: $spec->slug,
				title: $spec->title,
				fieldsSchema: $spec->fieldsSchema,
				spamConfig: $spamConfig,
				a11yConfig: $spec->a11yConfig,
				ajaxEnabled: $spec->ajaxEnabled,
				submitUrl: $spec->submitUrl,
				bootstrapUrl: $spec->bootstrapUrl,
			);
		}
		$preSanitized = $this->sanitizer->sanitize((string) ($rawInput['body'] ?? ''));
		$contentHash = hash('sha256', sprintf(
			'%d|%d|%s',
			$siteId,
			$targetId,
			mb_strtolower($preSanitized['text']),
		));

		$screenResult = $this->formRuntime->validateAndScreen($spec, $request, $rawInput, $contentHash, allowUnknownFields: true);

		if (!$screenResult->valid) {
			return [
				'ok' => false,
				'httpStatus' => $screenResult->httpStatus,
				'error' => $screenResult->rejectionMessage,
				'errors' => $screenResult->validationErrors,
			];
		}

		if ($screenResult->isRejected()) {
			if ($screenResult->silentReject) {
				return [
					'ok' => true,
					'httpStatus' => 200,
					'silentReject' => true,
				];
			}

			return [
				'ok' => false,
				'httpStatus' => $screenResult->httpStatus,
				'error' => $screenResult->rejectionMessage,
			];
		}

		$config = $this->settings->getForSite($site);
		$sanitized = $this->sanitizer->sanitize((string) ($screenResult->normalizedPayload['body'] ?? ''));
		if ('' === $sanitized['text']) {
			return [
				'ok' => false,
				'httpStatus' => 422,
				'error' => 'Comment body cannot be empty.',
				'errors' => ['body' => ['Comment body cannot be empty.']],
			];
		}

		$maxBodyLength = (int) ($config['maxBodyLength'] ?? 5000);
		if (mb_strlen($sanitized['text']) > $maxBodyLength) {
			return [
				'ok' => false,
				'httpStatus' => 422,
				'error' => sprintf('Comment exceeds maximum length of %d characters.', $maxBodyLength),
				'errors' => ['body' => [sprintf('Comment exceeds maximum length of %d characters.', $maxBodyLength)]],
			];
		}

		// Explicitly restrict comment_author_url to http/https schemes.
		$authorUrl = null;
		if (true === ($config['allowAuthorUrl'] ?? false)) {
			$rawUrl = trim((string) ($screenResult->normalizedPayload['author_url'] ?? ''));
			if ('' !== $rawUrl) {
				$scheme = strtolower((string) parse_url($rawUrl, PHP_URL_SCHEME));
				if (!in_array($scheme, ['http', 'https'], true)) {
					return [
						'ok' => false,
						'httpStatus' => 422,
						'error' => 'Website URL must use http:// or https://.',
						'errors' => ['author_url' => ['Website URL must use http:// or https://.']],
					];
				}
				$authorUrl = mb_substr($rawUrl, 0, 512);
			}
		}

		$authorName = null !== $user ?
			($user->getUsername() ?? $user->getUserIdentifier()) :
			trim((string) ($screenResult->normalizedPayload['author_name'] ?? 'Anonymous'));
		$authorEmail = null !== $user ?
			($user->getEmails()[0] ?? null) :
			trim((string) ($screenResult->normalizedPayload['author_email'] ?? ''));
		$normalizedEmail = (is_string($authorEmail) && '' !== $authorEmail) ? mb_strtolower($authorEmail) : null;

		$initialStatus = $this->resolveInitialStatus($site, $config, $user, $normalizedEmail, $screenResult->isFlaggedSpam());

		$comment = new Comment();
		$comment->setSiteId($siteId);
		$comment->setCreatorId(null !== $user && (int) $user->getId() > 0 ? (int) $user->getId() : 0);
		$comment->setCreatedDate(new \DateTimeImmutable());
		$comment->setTargetId($targetId);
		$comment->setTargetType($this->policyEvaluator->resolveLogicalObjectType($target));
		if (null !== $parent) {
			$comment->setParentId((int) $parent->getId());
			$comment->setRootId($parent->getRootId() ?? (int) $parent->getId());
			$comment->setDepth($parent->getDepth() + 1);
		} else {
			$comment->setDepth(0);
		}
		$comment->setAuthorName(mb_substr($authorName, 0, 160));
		$comment->setAuthorEmail($normalizedEmail);
		$comment->setAuthorUrl($authorUrl);
		$comment->setBodyHtml($sanitized['html']);
		$comment->setBodyText($sanitized['text']);
		$comment->setIpHash($this->formRuntime->hashClientIp($siteId, $request->getClientIp() ?? '127.0.0.1'));
		$comment->setSpamScore($screenResult->spamScore);
		$comment->setSpamSignals($screenResult->spamSignals);
		$comment->setStatus($initialStatus);

		$this->entityManager->persist($comment);
		$this->entityManager->flush();

		// Record duplicate fingerprint ONLY after spam screening and persistence succeed.
		$this->formRuntime->recordDuplicateFingerprint($spec, $contentHash);

		$this->auditRecorder->record(
			summary: sprintf('Comment #%d created on %s #%d with status %s', (int) $comment->getId(), (string) $comment->getTargetType(), $targetId, $initialStatus),
			action: 'comment_created',
			objectType: 'comment',
			objectId: $comment->getId(),
			afterState: ['status' => $initialStatus, 'targetId' => $targetId, 'spamScore' => $screenResult->spamScore],
			siteId: $siteId,
			actorType: null !== $user ? 'user' : 'anonymous',
		);

		$this->dispatchCreationOutbound($site, $comment);

		return [
			'ok' => true,
			'httpStatus' => 201,
			'comment' => $comment,
		];
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function resolveInitialStatus(
		Site $site,
		array $config,
		?User $user,
		?string $normalizedEmail,
		bool $flaggedSpam,
	): string {
		if ($flaggedSpam) {
			return Comment::STATUS_SPAM;
		}

		if (null !== $user && $this->isModerator($site, $user)) {
			return Comment::STATUS_APPROVED;
		}

		$mode = (string) ($config['moderationMode'] ?? CommentSettings::MODERATION_MODERATE_ALL);
		if (CommentSettings::MODERATION_AUTO_APPROVE === $mode) {
			return Comment::STATUS_APPROVED;
		}

		if (CommentSettings::MODERATION_REQUIRE_PRIOR_APPROVAL === $mode || true === ($config['requirePriorApproval'] ?? false)) {
			$userId = null !== $user ? (int) $user->getId() : null;
			if ($this->comments->hasPriorApprovedComment((int) $site->getId(), $userId, $normalizedEmail)) {
				return Comment::STATUS_APPROVED;
			}
		}

		return Comment::STATUS_PENDING;
	}

	private function isModerator(Site $site, User $user): bool
	{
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

	private function dispatchCreationOutbound(Site $site, Comment $comment): void
	{
		$eventType = match ($comment->getStatus()) {
			Comment::STATUS_APPROVED => 'comment.approved',
			Comment::STATUS_SPAM => 'comment.marked_spam',
			default => 'comment.pending',
		};

		$this->webhookDispatcher?->dispatch($site, $comment, 'comment.created');
		$this->webhookDispatcher?->dispatch($site, $comment, $eventType);
		$this->notificationDispatcher?->dispatch($site, $comment, 'comment.created');
		$this->notificationDispatcher?->dispatch($site, $comment, $eventType);
		if (Comment::STATUS_APPROVED === $comment->getStatus() && null !== $comment->getParentId()) {
			$this->notificationDispatcher?->dispatch($site, $comment, 'comment.reply_created');
		}
		$this->integrationDispatcher?->dispatch($site, $comment, 'comment.created');
		$this->integrationDispatcher?->dispatch($site, $comment, $eventType);
	}
}
