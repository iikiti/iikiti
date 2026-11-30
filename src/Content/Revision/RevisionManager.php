<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Revision\Diff\BlockTreeDiffer;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Application service for listing, inspecting, diffing, checkpointing,
 * previewing and restoring immutable content revisions. Controllers and CLI
 * commands delegate here (API-first).
 */
final readonly class RevisionManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentTargetLock $lock,
		private RevisionTargetRegistry $targets,
		private RevisionRecorder $recorder,
		private ContentRevisionRepository $revisions,
		private BlockTreeDiffer $differ,
		private RevisionPreviewRenderer $previewRenderer,
		private PresenceStore $presence,
		private ?AuditRecorder $auditRecorder = null,
		private readonly ?ContentPublishingManager $publishingManager = null,
	) {
	}

	/**
	 * @return array{items:list<array<string,mixed>>, nextCursor:?int}
	 */
	public function list(
		string $type,
		int $id,
		User $user,
		?RevisionKind $kind = null,
		?RevisionState $state = null,
		?int $before = null,
		int $limit = 50,
		?int $scopedSiteId = null,
	): array {
		[$provider, $target] = $this->loadAndAuthorize($type, $id, $user, 'read', $scopedSiteId);

		return $this->revisions->listMetadata($target->getSiteId(), $provider->type(), $id, $kind, $state, $before, $limit);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function get(string $type, int $id, int $number, User $user, ?int $scopedSiteId = null): array
	{
		[$provider, $target] = $this->loadAndAuthorize($type, $id, $user, 'read', $scopedSiteId);
		$revision = $this->revisions->findOneByNumber($target->getSiteId(), $provider->type(), $id, $number);
		if (!$revision instanceof ContentRevision) {
			throw new NotFoundHttpException('Revision not found.');
		}

		return $this->serializeRevision($revision);
	}

	/**
	 * @param int|string $from revision number or 'draft' / 'published'
	 * @param int|string $to   revision number or 'draft' / 'published'
	 *
	 * @return array{from:array<string,mixed>, to:array<string,mixed>, diff:array<string,mixed>}
	 */
	public function diff(string $type, int $id, int|string $from, int|string $to, User $user, ?int $scopedSiteId = null): array
	{
		[$provider, $target] = $this->loadAndAuthorize($type, $id, $user, 'read', $scopedSiteId);
		[$fromMeta, $fromSnapshot] = $this->resolveSide($provider, $target, $from);
		[$toMeta, $toSnapshot] = $this->resolveSide($provider, $target, $to);

		return [
			'from' => $fromMeta,
			'to' => $toMeta,
			'diff' => $this->differ->diff($fromSnapshot, $toSnapshot)->toArray(),
		];
	}

	public function previewHtml(string $type, int $id, int $number, User $user, ?int $scopedSiteId = null): string
	{
		[$provider, $target] = $this->loadAndAuthorize($type, $id, $user, 'read', $scopedSiteId);
		$revision = $this->revisions->findOneByNumber($target->getSiteId(), $provider->type(), $id, $number);
		if (!$revision instanceof ContentRevision) {
			throw new NotFoundHttpException('Revision not found.');
		}

		return $this->previewRenderer->render($revision->getSnapshot(), $provider->type(), $target);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function createCheckpoint(string $type, int $id, User $user, ?string $note = null, ?int $scopedSiteId = null): array
	{
		$outcome = $this->lock->run($type, $id, function (RevisionTargetProviderInterface $provider, DbObject $target, \DateTimeImmutable $now) use ($user, $note, $scopedSiteId): array {
			$this->assertSiteScope($target, $scopedSiteId);
			if (!$provider->authorize($user, $target, 'write')) {
				throw new AccessDeniedHttpException('Forbidden.');
			}

			$draft = $provider->snapshot($target, RevisionState::Draft);
			$this->recorder->captureDraft($provider->type(), $target, $draft, $user, $now, force: true);

			$checkpoint = $this->recorder->record(
				$provider->type(),
				$target,
				RevisionKind::Checkpoint,
				RevisionState::Draft,
				$draft,
				$now,
				$user->getId(),
				$user->getUsername(),
				$note,
			);
			$this->entityManager->persist($target);
			$this->entityManager->flush();

			if (null === $checkpoint) {
				$checkpoint = $this->revisions->findLatestByState($target->getSiteId(), $provider->type(), (int) $target->getId(), RevisionState::Draft);
				if (!$checkpoint instanceof ContentRevision) {
					throw new \RuntimeException('Checkpoint could not be loaded.');
				}

				return ['created' => false, 'revision' => $this->serializeRevision($checkpoint)];
			}

			return ['created' => true, 'revision' => $this->serializeRevision($checkpoint)];
		});

		if (null === $outcome) {
			throw new NotFoundHttpException('Revision target not found.');
		}

		if ($outcome['created']) {
			$this->auditRecorder?->record(
				summary: sprintf('Created checkpoint revision #%d for %s #%d', $outcome['revision']['revisionNumber'], $type, $id),
				action: 'created',
				objectType: $this->auditObjectType($type),
				objectId: $id,
				details: ['targetType' => $type, 'revisionNumber' => $outcome['revision']['revisionNumber']],
			);
		}

		return $outcome;
	}

	/**
	 * @param array{blocks?:int|string, settings?:int|string} $ifMatch
	 *
	 * @return array<string,mixed>
	 */
	public function restore(
		string $type,
		int $id,
		int $revisionNumber,
		User $user,
		RestoreScope $scope = RestoreScope::Both,
		?string $note = null,
		bool $publish = false,
		array $ifMatch = [],
		?int $scopedSiteId = null,
	): array {
		$outcome = $this->lock->run($type, $id, function (RevisionTargetProviderInterface $provider, DbObject $target, \DateTimeImmutable $now) use ($id, $revisionNumber, $user, $scope, $note, $publish, $ifMatch, $scopedSiteId): array {
			$this->assertSiteScope($target, $scopedSiteId);
			if (!$provider->authorize($user, $target, 'write') || ($publish && !$provider->authorize($user, $target, 'publish'))) {
				throw new AccessDeniedHttpException('Forbidden.');
			}

			$channels = $provider->channels();
			$effectiveScope = $this->resolveEffectiveScope($scope, $channels);

			$versions = $provider->versions($target);
			if (
				($effectiveScope->includesBlocks() && isset($ifMatch['blocks']) && (string) ($versions['blocks'] ?? 0) !== (string) $ifMatch['blocks'])
				|| ($effectiveScope->includesSettings() && isset($ifMatch['settings']) && (string) ($versions['settings'] ?? 0) !== (string) $ifMatch['settings'])
			) {
				return ['ok' => false, 'conflict' => true, 'versions' => $versions];
			}

			$source = $this->revisions->findOneByNumber($target->getSiteId(), $provider->type(), $id, $revisionNumber);
			if (!$source instanceof ContentRevision) {
				throw new NotFoundHttpException('Revision not found.');
			}

			$currentDraft = $provider->snapshot($target, RevisionState::Draft);
			$this->recorder->captureDraft($provider->type(), $target, $currentDraft, $user, $now, force: true);

			$provider->applyToDraft($target, $source->getSnapshot(), $effectiveScope);
			$newEpoch = $this->bumpEpoch($target);
			$restoredDraft = $provider->snapshot($target, RevisionState::Draft);

			$restoreRevision = $this->recorder->record(
				$provider->type(),
				$target,
				RevisionKind::Restore,
				RevisionState::Draft,
				$restoredDraft,
				$now,
				$user->getId(),
				$user->getUsername(),
				$note,
				['restored_from_revision' => $revisionNumber, 'restore_scope' => $effectiveScope->value],
			);
			$this->recorder->markDraftCaptured($target, $restoredDraft, $user, $now);

			$publishedRevision = null;
			if ($publish && null === $this->publishingManager) {
				$provider->publishChannels($target, $effectiveScope);
				$publishKind = !$effectiveScope->includesBlocks() ? RevisionKind::SettingsPublish : RevisionKind::Publish;
				$publishedRevision = $this->recorder->record(
					$provider->type(),
					$target,
					$publishKind,
					RevisionState::Published,
					$provider->snapshot($target, RevisionState::Published),
					$now,
					$user->getId(),
					$user->getUsername(),
					$note,
					['restored_from_revision' => $revisionNumber, 'restore_scope' => $effectiveScope->value],
				);
			}

			$this->entityManager->persist($target);
			$this->entityManager->flush();

			$head = $publishedRevision ?? $restoreRevision ?? $this->revisions->findLatest($target->getSiteId(), $provider->type(), $id);

			return [
				'ok' => true,
				'conflict' => false,
				'epoch' => $newEpoch,
				'versions' => $provider->versions($target),
				'revisionNumber' => $head?->getRevisionNumber() ?? $revisionNumber,
				'published' => $publish,
				'scope' => $effectiveScope->value,
			];
		});

		if (null === $outcome) {
			throw new NotFoundHttpException('Revision target not found.');
		}

		if (true === $outcome['ok']) {
			if ($publish && null !== $this->publishingManager) {
				$pubOutcome = $this->publishingManager->requestPublish($type, $id, $user);
				$outcome['published'] = true === $pubOutcome['ok'];
				$outcome['publishingState'] = $pubOutcome['publishingState'];
				if (!$pubOutcome['ok']) {
					$outcome['workflowRequired'] = true;
					$outcome['error'] = $pubOutcome['error'] ?? 'Approval workflow required before publishing.';
				}
			}
			$this->presence->setContentReplaced($type, $id, (int) $outcome['epoch'], (int) $outcome['revisionNumber'], $user->getUsername());
			$this->auditRecorder?->record(
				summary: sprintf('Restored %s #%d to revision #%d (%s)%s', $type, $id, $revisionNumber, $outcome['scope'], $publish ? ' and published' : ''),
				action: 'updated',
				objectType: $this->auditObjectType($type),
				objectId: $id,
				details: [
					'targetType' => $type,
					'restoredFromRevision' => $revisionNumber,
					'newRevisionNumber' => $outcome['revisionNumber'],
					'scope' => $outcome['scope'],
					'published' => $publish,
				],
			);
		}

		return $outcome;
	}

	/**
	/**
	 * @param 'read'|'write'|'publish' $action
	 *
	 * @return array{0:RevisionTargetProviderInterface, 1:DbObject}
	 */
	private function loadAndAuthorize(string $type, int $id, User $user, string $action, ?int $scopedSiteId): array
	{
		$provider = $this->targets->get($type);
		$target = $provider?->load($id);
		if (null === $provider || null === $target) {
			throw new NotFoundHttpException('Revision target not found.');
		}
		$this->assertSiteScope($target, $scopedSiteId);
		if (!$provider->authorize($user, $target, $action)) {
			throw new AccessDeniedHttpException('Forbidden.');
		}

		return [$provider, $target];
	}

	private function assertSiteScope(DbObject $target, ?int $scopedSiteId): void
	{
		if (null === $scopedSiteId) {
			return;
		}
		$targetSiteId = (int) $target->getSiteId();
		if ($targetSiteId === $scopedSiteId) {
			return;
		}
		// Global (site_id = 0) templates and reusable blocks are intentionally readable across sites.
		if (($target instanceof Template || $target instanceof \iikiti\CMS\Entity\Object\ReusableBlock) && 0 === $targetSiteId) {
			return;
		}

		throw new NotFoundHttpException('Revision target not found.');
	}

	/**
	 * @param list<'blocks'|'settings'> $channels
	 */
	private function resolveEffectiveScope(RestoreScope $requested, array $channels): RestoreScope
	{
		$hasBlocks = in_array('blocks', $channels, true);
		$hasSettings = in_array('settings', $channels, true);

		if (RestoreScope::Blocks === $requested && !$hasBlocks) {
			throw new \InvalidArgumentException('This target does not support restoring blocks.');
		}
		if (RestoreScope::Settings === $requested && !$hasSettings) {
			throw new \InvalidArgumentException('This target does not support restoring settings.');
		}
		if (RestoreScope::Both === $requested && !$hasBlocks && $hasSettings) {
			return RestoreScope::Settings;
		}

		return $requested;
	}

	/**
	 * @return array{0:array<string,mixed>, 1:RevisionSnapshot}
	 */
	private function resolveSide(RevisionTargetProviderInterface $provider, DbObject $target, int|string $ref): array
	{
		if ('draft' === $ref || 'published' === $ref) {
			$state = 'draft' === $ref ? RevisionState::Draft : RevisionState::Published;

			return [
				['ref' => $ref, 'state' => $state->value, 'revisionNumber' => null],
				$provider->snapshot($target, $state),
			];
		}
		if (is_string($ref) && ctype_digit($ref)) {
			$ref = (int) $ref;
		}
		if (!is_int($ref) || $ref <= 0) {
			throw new \InvalidArgumentException('Revision reference must be a positive integer, "draft", or "published".');
		}

		$revision = $this->revisions->findOneByNumber($target->getSiteId(), $provider->type(), (int) $target->getId(), $ref);
		if (!$revision instanceof ContentRevision) {
			throw new NotFoundHttpException(sprintf('Revision #%d not found.', $ref));
		}

		return [
			[
				'ref' => (string) $ref,
				'revisionNumber' => $revision->getRevisionNumber(),
				'kind' => $revision->getKind()->value,
				'state' => $revision->getState()->value,
				'createdDate' => $revision->getCreatedDate()->format(\DateTimeInterface::ATOM),
				'authorLabel' => $revision->getAuthorLabel(),
			],
			$revision->getSnapshot(),
		];
	}

	private function bumpEpoch(DbObject $target): int
	{
		$current = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
		$next = (is_numeric($current) ? (int) $current : 0) + 1;
		$target->setProperty(RoomChannel::EPOCH_PROPERTY, $next);

		return $next;
	}

	/** @return array<string,mixed> */
	private function serializeRevision(ContentRevision $revision): array
	{
		$snapshot = $revision->getSnapshot();

		return [
			'id' => (string) $revision->getId(),
			'siteId' => (int) $revision->getSiteId(),
			'targetType' => $revision->getTargetType(),
			'targetId' => (int) $revision->getTargetId(),
			'revisionNumber' => $revision->getRevisionNumber(),
			'kind' => $revision->getKind()->value,
			'state' => $revision->getState()->value,
			'contentHash' => $revision->getContentHash(),
			'schemaVersion' => $revision->getSchemaVersion(),
			'authorId' => null === $revision->getAuthorId() ? null : (string) $revision->getAuthorId(),
			'authorLabel' => $revision->getAuthorLabel(),
			'changeNote' => $revision->getChangeNote(),
			'metadata' => $revision->getMetadata(),
			'createdDate' => $revision->getCreatedDate()->format(\DateTimeInterface::ATOM),
			'blocks' => $snapshot->blocks,
			'settings' => $snapshot->settings,
		];
	}

	private function auditObjectType(string $type): string
	{
		return match ($type) {
			'template' => 'Template',
			'reusable_block' => 'ReusableBlock',
			'site_home' => 'Site',
			default => 'Page',
		};
	}
}
