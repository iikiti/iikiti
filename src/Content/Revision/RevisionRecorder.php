<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ContentRevisionRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Append-only recording rules. Runs inside the caller's {@see ContentTargetLock}
 * transaction and never modifies an existing revision.
 *
 * Autosaves are coalesced without mutating anything: when an edit is about to
 * overwrite the draft, the *pre-save* draft is first snapshotted as an `autosave`
 * revision — but only if it was not captured yet and either the author changes
 * or the target's newest revision is older than the autosave window. The result
 * is about one revision per author editing session instead of one per keystroke.
 */
final class RevisionRecorder
{
	public const PROPERTY_CAPTURED_HASH = 'draft_captured_hash';
	public const PROPERTY_LAST_AUTHOR = 'draft_last_author_id';
	public const PROPERTY_LAST_SAVED_AT = 'draft_last_saved_at';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly RevisionNumberAllocator $numbers,
		private readonly ContentRevisionRepository $revisions,
		#[Autowire('%content_revisions_autosave_window%')]
		private readonly int $autosaveWindowSeconds = 600,
	) {
	}

	/**
	 * Persists a new revision, or returns null when it would duplicate the target's newest revision of the same
	 * state (explicit, noted checkpoints are always written).
	 *
	 * @param array<string,mixed>|null $metadata
	 */
	public function record(
		string $type,
		DbObject $target,
		RevisionKind $kind,
		RevisionState $state,
		RevisionSnapshot $snapshot,
		\DateTimeImmutable $now,
		int|string|null $authorId = null,
		?string $authorLabel = null,
		?string $note = null,
		?array $metadata = null,
	): ?ContentRevision {
		$targetId = (int) $target->getId();
		$latest = $this->revisions->findLatestByState($target->getSiteId(), $type, $targetId, $state);
		$explicitCheckpoint = RevisionKind::Checkpoint === $kind && null !== ContentRevision::normalizeNote($note);
		if (!$explicitCheckpoint && null !== $latest && $latest->getContentHash() === $snapshot->hash()) {
			return null;
		}

		$revision = new ContentRevision(
			$target->getSiteId(),
			$type,
			$targetId,
			$this->numbers->next($type, $targetId),
			$kind,
			$state,
			$snapshot,
			$authorId,
			$authorLabel,
			$note,
			$metadata,
			$now,
		);
		$this->entityManager->persist($revision);

		return $revision;
	}

	/**
	 * Snapshots the draft that is about to be overwritten, if it was not captured yet.
	 *
	 * @param bool $force skip the coalescing rules (publish, restore, replace, checkpoint never lose a draft)
	 */
	public function captureDraft(
		string $type,
		DbObject $target,
		RevisionSnapshot $currentDraft,
		?User $incomingAuthor,
		\DateTimeImmutable $now,
		bool $force = false,
	): ?ContentRevision {
		$hash = $currentDraft->hash();
		if ($this->stringProperty($target, self::PROPERTY_CAPTURED_HASH) === $hash) {
			return null;
		}
		if (self::isSnapshotEmpty($currentDraft)) {
			$target->setProperty(self::PROPERTY_CAPTURED_HASH, $hash);

			return null;
		}
		$previousAuthorId = $this->stringProperty($target, self::PROPERTY_LAST_AUTHOR);
		if (!$force && !$this->shouldCapture($type, $target, $previousAuthorId, $incomingAuthor, $now)) {
			return null;
		}

		$previousAuthor = null === $previousAuthorId ? null : $this->entityManager->find(User::class, $previousAuthorId);
		$lastSavedAt = $this->stringProperty($target, self::PROPERTY_LAST_SAVED_AT);
		$metadata = null !== $lastSavedAt ? ['draft_saved_at' => $lastSavedAt] : null;
		$revision = $this->record(
			$type,
			$target,
			RevisionKind::Autosave,
			RevisionState::Draft,
			$currentDraft,
			$now,
			$previousAuthorId,
			$previousAuthor instanceof User ? $previousAuthor->getUsername() : null,
			metadata: $metadata,
		);
		// Even when deduplicated against an identical revision the draft counts as captured.
		$target->setProperty(self::PROPERTY_CAPTURED_HASH, $hash);

		return $revision;
	}

	/** Remembers who last wrote the draft and when, so a later capture records both. */
	public function noteDraftSaved(DbObject $target, ?User $author, ?\DateTimeImmutable $now = null): void
	{
		$savedAt = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
			->setTimezone(new \DateTimeZone('UTC'))
			->format(\DateTimeInterface::ATOM);
		$target->setProperty(self::PROPERTY_LAST_AUTHOR, null === $author?->getId() ? null : (string) $author->getId());
		$target->setProperty(self::PROPERTY_LAST_SAVED_AT, $savedAt);
	}

	/** After a restore/replace wrote the draft: it equals the revision just recorded, so it is captured. */
	public function markDraftCaptured(DbObject $target, RevisionSnapshot $draft, ?User $author, ?\DateTimeImmutable $now = null): void
	{
		$target->setProperty(self::PROPERTY_CAPTURED_HASH, $draft->hash());
		$this->noteDraftSaved($target, $author, $now);
	}

	private static function isSnapshotEmpty(RevisionSnapshot $snapshot): bool
	{
		if ([] !== $snapshot->settings) {
			return false;
		}
		if (null === $snapshot->blocks || [] === $snapshot->blocks) {
			return true;
		}
		foreach ($snapshot->blocks as $regionBlocks) {
			if (is_array($regionBlocks) && [] !== $regionBlocks) {
				return false;
			}
		}

		return true;
	}

	private function shouldCapture(string $type, DbObject $target, ?string $previousAuthorId, ?User $incomingAuthor, \DateTimeImmutable $now): bool
	{
		$incomingAuthorId = null === $incomingAuthor?->getId() ? null : (string) $incomingAuthor->getId();
		if ($previousAuthorId !== $incomingAuthorId) {
			return true;
		}

		$latest = $this->revisions->findLatest($target->getSiteId(), $type, (int) $target->getId());
		if (null !== $latest) {
			return $now->getTimestamp() - $latest->getCreatedDate()->getTimestamp() >= $this->autosaveWindowSeconds;
		}

		// No revision exists yet: coalesce against draft_last_saved_at when present, or capture legacy pre-existing drafts immediately.
		$lastSavedAt = $this->stringProperty($target, self::PROPERTY_LAST_SAVED_AT);
		if (null === $lastSavedAt) {
			return true;
		}
		try {
			$lastSaved = new \DateTimeImmutable($lastSavedAt);
		} catch (\Throwable) {
			return true;
		}

		return $now->getTimestamp() - $lastSaved->getTimestamp() >= $this->autosaveWindowSeconds;
	}

	private function stringProperty(DbObject $target, string $name): ?string
	{
		$value = $target->getProperties()->get($name)?->getValue();

		return is_scalar($value) && '' !== (string) $value ? (string) $value : null;
	}
}
