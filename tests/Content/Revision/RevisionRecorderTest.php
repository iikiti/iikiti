<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Revision;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionNumberAllocator;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ContentRevisionRepository;
use PHPUnit\Framework\TestCase;

final class RevisionRecorderTest extends TestCase
{
	private const WINDOW = 600;

	/** @var array<string,int> */
	private array $counters = [];
	/** @var list<ContentRevision> */
	private array $stored = [];

	protected function setUp(): void
	{
		$this->counters = [];
		$this->stored = [];
	}

	public function testRecordNumbersPerTargetAndDeduplicatesIdenticalSnapshots(): void
	{
		$recorder = $this->recorder();
		$template = $this->template();
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');
		$snapshot = new RevisionSnapshot(['main' => []], ['a' => 1]);

		$first = $recorder->record('template', $template, RevisionKind::Publish, RevisionState::Published, $snapshot, $now);
		self::assertSame(1, $first?->getRevisionNumber());
		self::assertNull($recorder->record('template', $template, RevisionKind::Publish, RevisionState::Published, $snapshot, $now->modify('+1 minute')));

		$changed = $recorder->record('template', $template, RevisionKind::Publish, RevisionState::Published, new RevisionSnapshot(['main' => []], ['a' => 2]), $now->modify('+2 minutes'));
		self::assertSame(2, $changed?->getRevisionNumber());
		// A different state is deduplicated independently of the published history.
		self::assertSame(3, $recorder->record('template', $template, RevisionKind::Autosave, RevisionState::Draft, $snapshot, $now)?->getRevisionNumber());
	}

	public function testNotedCheckpointsAreWrittenEvenWhenContentIsUnchanged(): void
	{
		$recorder = $this->recorder();
		$template = $this->template();
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');
		$snapshot = new RevisionSnapshot([], ['a' => 1]);

		self::assertNotNull($recorder->record('template', $template, RevisionKind::Checkpoint, RevisionState::Draft, $snapshot, $now, note: 'milestone'));
		self::assertNotNull($recorder->record('template', $template, RevisionKind::Checkpoint, RevisionState::Draft, $snapshot, $now, note: 'again'));
		self::assertNull($recorder->record('template', $template, RevisionKind::Checkpoint, RevisionState::Draft, $snapshot, $now));
	}

	public function testEmptyBaselineDraftIsSkippedWhilePreExistingNonEmptyDraftIsCaptured(): void
	{
		$recorder = $this->recorder();
		$template = $this->template();
		$author = $this->user(5);
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');

		$empty = new RevisionSnapshot(['main' => []], []);
		self::assertNull($recorder->captureDraft('template', $template, $empty, $author, $now));
		self::assertSame($empty->hash(), $template->getProperties()->get(RevisionRecorder::PROPERTY_CAPTURED_HASH)?->getValue());

		$legacyTemplate = $this->template();
		$preExisting = new RevisionSnapshot(['main' => [['id' => 'legacy']]], []);
		$captured = $recorder->captureDraft('template', $legacyTemplate, $preExisting, $author, $now);
		self::assertNotNull($captured);
		self::assertNull($captured->getAuthorId());
		self::assertSame(RevisionKind::Autosave, $captured->getKind());
	}

	public function testCaptureDraftCoalescesWithinTheWindowForTheSameAuthor(): void
	{
		$recorder = $this->recorder();
		$template = $this->template();
		$author = $this->user(7);
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');
		$savedAt = new \DateTimeImmutable('2026-11-29T14:00:00+02:00');

		// First save on an empty template: empty baseline is skipped, author and save time are noted.
		self::assertNull($recorder->captureDraft('template', $template, new RevisionSnapshot(['main' => []], []), $author, $now));
		$recorder->noteDraftSaved($template, $author, $savedAt);
		self::assertSame('2026-11-29T12:00:00+00:00', $template->getProperties()->get(RevisionRecorder::PROPERTY_LAST_SAVED_AT)?->getValue());

		// Same author, inside the window: the pre-save draft is not captured.
		self::assertNull($recorder->captureDraft('template', $template, new RevisionSnapshot(['main' => [['id' => 'a']]], []), $author, $now->modify('+2 minutes')));

		// Same author, window elapsed (since no prior revision exists, first non-empty draft captures; test with prior revision too).
		$captured = $recorder->captureDraft('template', $template, new RevisionSnapshot(['main' => [['id' => 'a']]], []), $author, $now->modify(sprintf('+%d seconds', self::WINDOW + 1)));
		self::assertNotNull($captured);
		self::assertSame('7', (string) $captured->getAuthorId());
		self::assertSame(['draft_saved_at' => '2026-11-29T12:00:00+00:00'], $captured->getMetadata());
		self::assertEquals($now->modify(sprintf('+%d seconds', self::WINDOW + 1)), $captured->getCreatedDate());

		// With a recent revision already recorded, same author inside the window is coalesced.
		$recorder->noteDraftSaved($template, $author, $now->modify(sprintf('+%d seconds', self::WINDOW + 10)));
		self::assertNull($recorder->captureDraft('template', $template, new RevisionSnapshot(['main' => [['id' => 'b']]], []), $author, $now->modify(sprintf('+%d seconds', self::WINDOW + 30))));
	}

	public function testCaptureDraftIsImmediateWhenTheAuthorChanges(): void
	{
		$recorder = $this->recorder();
		$template = $this->template();
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');

		$recorder->captureDraft('template', $template, new RevisionSnapshot([], []), $this->user(1), $now);
		$recorder->noteDraftSaved($template, $this->user(1), $now);

		$byOther = $recorder->captureDraft('template', $template, new RevisionSnapshot(['main' => [['id' => 'x']]], []), $this->user(2), $now->modify('+10 seconds'));
		self::assertNotNull($byOther, 'A different author must not wait for the window.');
		self::assertSame('1', (string) $byOther->getAuthorId());
		self::assertSame(['draft_saved_at' => '2026-11-29T12:00:00+00:00'], $byOther->getMetadata());
	}

	public function testAlreadyCapturedDraftsAreNotCapturedAgainAndForceBypassesTheWindow(): void
	{
		$recorder = $this->recorder();
		$template = $this->template();
		$author = $this->user(3);
		$now = new \DateTimeImmutable('2026-11-29T12:00:00Z');
		$draft = new RevisionSnapshot(['main' => [['id' => 'a']]], []);

		self::assertNotNull($recorder->captureDraft('template', $template, $draft, $author, $now, force: true));
		self::assertNull($recorder->captureDraft('template', $template, $draft, $author, $now, force: true), 'Same hash is already captured.');

		$recorder->noteDraftSaved($template, $author);
		$next = new RevisionSnapshot(['main' => [['id' => 'b']]], []);
		self::assertNull($recorder->captureDraft('template', $template, $next, $author, $now->modify('+1 minute')));
		self::assertNotNull($recorder->captureDraft('template', $template, $next, $author, $now->modify('+1 minute'), force: true));
	}

	private function recorder(): RevisionRecorder
	{
		$connection = $this->createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $name): string => '"'.$name.'"');
		$connection->method('fetchOne')->willReturnCallback(function (string $sql, array $params): int {
			$key = $params['type'].':'.$params['id'];

			return $this->counters[$key] = ($this->counters[$key] ?? 0) + 1;
		});
		$numbers = new RevisionNumberAllocator($connection, new DatabaseTableNameResolver($connection));

		$repository = $this->createStub(ContentRevisionRepository::class);
		$repository->method('findLatest')->willReturnCallback(fn (): ?ContentRevision => [] === $this->stored ? null : $this->stored[array_key_last($this->stored)]);
		$repository->method('findLatestByState')->willReturnCallback(function ($siteId, $type, $id, RevisionState $state): ?ContentRevision {
			$matching = array_values(array_filter($this->stored, static fn (ContentRevision $r): bool => $r->getState() === $state));

			return [] === $matching ? null : $matching[array_key_last($matching)];
		});

		$entityManager = $this->createStub(EntityManagerInterface::class);
		$entityManager->method('persist')->willReturnCallback(function (object $entity): void {
			if ($entity instanceof ContentRevision) {
				$this->stored[] = $entity;
			}
		});
		$entityManager->method('find')->willReturnCallback(fn (string $class, mixed $id): ?object => User::class === $class ? $this->user((int) $id) : null);

		return new RevisionRecorder($entityManager, $numbers, $repository, self::WINDOW);
	}

	private function template(): Template
	{
		$template = new Template();
		(new \ReflectionProperty(DbObject::class, 'properties'))->setValue($template, new ArrayCollection());
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($template, 11);
		$template->setSiteId(0);

		return $template;
	}

	private function user(int $id): User
	{
		$user = $this->createStub(User::class);
		$user->method('getId')->willReturn($id);
		$user->method('getUsername')->willReturn('user-'.$id);

		return $user;
	}
}
