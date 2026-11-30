<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RevisionAuthorRedactor;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;

/**
 * Exercises the content_revisions migration against the dev/test PostgreSQL
 * database inside a rolled-back transaction: immutability triggers, the
 * cascade from object_identity across quarter partitions, relocation and the
 * ORM insert path.
 */
final class ContentRevisionStorageTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private const SCHEMA = 'iikiti_iikiti';
	/** Existing sites whose current + upcoming quarter partitions the migration created. */
	private const SITE_A = 1;
	private const SITE_B = 9;

	private Connection $connection;
	private EntityManagerInterface $entityManager;
	private int $savepoint = 0;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->entityManager = self::getService(EntityManagerInterface::class);
		$this->connection = $this->entityManager->getConnection();
		$this->connection->beginTransaction();
		$partitions = new SitePartitionManager($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		foreach ([self::SITE_A, self::SITE_B] as $siteId) {
			foreach (['objects', 'content_revisions'] as $root) {
				$partitions->ensurePartition($root, $siteId, $this->currentQuarter());
				$partitions->ensurePartition($root, $siteId, $this->nextQuarter());
			}
		}
	}

	protected function tearDown(): void
	{
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		(new \ReflectionProperty(SiteRegistry::class, 'initialized'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'populated'))->setValue(null, false);
		(new \ReflectionProperty(SiteRegistry::class, 'siteStack'))->setValue(null, new \SplStack());
		parent::tearDown();
	}

	public function testInsertMustMatchTheTargetsCanonicalSite(): void
	{
		$target = $this->insertTarget(self::SITE_A);

		$this->insertRevision(self::SITE_A, $target, 1, 'checkpoint', $this->currentQuarter());
		$this->assertRejected(fn () => $this->insertRevision(self::SITE_B, $target, 2, 'checkpoint', $this->currentQuarter()));
	}

	public function testRowsAreImmutableExceptForRedaction(): void
	{
		$target = $this->insertTarget(self::SITE_A);
		$this->insertRevision(self::SITE_A, $target, 1, 'publish', $this->currentQuarter(), 4242, 'Jane Editor');

		$this->assertRejected(fn () => $this->connection->executeStatement(
			sprintf("UPDATE %s.content_revisions SET change_note = 'tampered' WHERE target_id = :id", self::SCHEMA),
			['id' => $target],
		));
		$this->assertRejected(fn () => $this->connection->executeStatement(
			sprintf("UPDATE %s.content_revisions SET blocks = '{\"tampered\": true}'::jsonb WHERE target_id = :id", self::SCHEMA),
			['id' => $target],
		));
		// Redacting only the label while changing nothing else is allowed; so is redacting both.
		self::assertSame(1, (int) $this->connection->executeStatement(
			sprintf('UPDATE %s.content_revisions SET author_id = NULL, author_label = NULL WHERE target_id = :id', self::SCHEMA),
			['id' => $target],
		));
		$row = $this->connection->fetchAssociative(sprintf('SELECT author_id, author_label, change_note FROM %s.content_revisions WHERE target_id = :id', self::SCHEMA), ['id' => $target]);
		self::assertIsArray($row);
		self::assertNull($row['author_id']);
		self::assertNull($row['author_label']);
	}

	public function testOnlyAutosaveRevisionsCanBeDeletedDirectly(): void
	{
		$target = $this->insertTarget(self::SITE_A);
		$this->insertRevision(self::SITE_A, $target, 1, 'autosave', $this->currentQuarter());
		$this->insertRevision(self::SITE_A, $target, 2, 'publish', $this->currentQuarter());

		self::assertSame(1, (int) $this->connection->executeStatement(sprintf("DELETE FROM %s.content_revisions WHERE target_id = :id AND kind = 'autosave'", self::SCHEMA), ['id' => $target]));
		$this->assertRejected(fn () => $this->connection->executeStatement(sprintf("DELETE FROM %s.content_revisions WHERE target_id = :id AND kind = 'publish'", self::SCHEMA), ['id' => $target]));
	}

	public function testDeletingTheTargetCascadesAcrossQuarterPartitionsAndHeads(): void
	{
		$target = $this->insertTarget(self::SITE_A);
		$this->insertRevision(self::SITE_A, $target, 1, 'publish', $this->currentQuarter());
		$this->insertRevision(self::SITE_A, $target, 2, 'checkpoint', $this->nextQuarter());
		$this->connection->executeStatement(
			sprintf("INSERT INTO %s.content_revision_heads (target_type, target_id, last_revision_number) VALUES ('template', :id, 2)", self::SCHEMA),
			['id' => $target],
		);
		self::assertSame(2, $this->countRevisions($target));

		$this->connection->executeStatement(sprintf('DELETE FROM %s.object_lookup WHERE id = :id', self::SCHEMA), ['id' => $target]);

		self::assertSame(0, $this->countRevisions($target));
		self::assertSame(0, (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s.content_revision_heads WHERE target_id = :id', self::SCHEMA), ['id' => $target]));
	}

	public function testRevisionsFollowTheirTargetToANewSiteAndOnlyThere(): void
	{
		$target = $this->insertTarget(self::SITE_A);
		$this->insertRevision(self::SITE_A, $target, 1, 'publish', $this->currentQuarter());
		$this->insertRevision(self::SITE_A, $target, 2, 'checkpoint', $this->nextQuarter());

		$relocate = fn () => $this->connection->executeStatement(
			sprintf('UPDATE %s.content_revisions SET site_id = :new WHERE site_id = :old AND target_id = :id', self::SCHEMA),
			['new' => self::SITE_B, 'old' => self::SITE_A, 'id' => $target],
		);

		// While the target is still on SITE_A the revisions may not move.
		$this->assertRejected($relocate);

		$this->connection->executeStatement(
			sprintf('UPDATE %s.object_lookup SET site_id = :new WHERE id = :id', self::SCHEMA),
			['new' => self::SITE_B, 'id' => $target],
		);
		self::assertSame(2, (int) $relocate());
		self::assertSame(2, (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.content_revisions WHERE site_id = :site AND target_id = :id', self::SCHEMA),
			['site' => self::SITE_B, 'id' => $target],
		));
		self::assertSame(0, (int) $this->connection->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s.content_revisions WHERE site_id = :site AND target_id = :id', self::SCHEMA),
			['site' => self::SITE_A, 'id' => $target],
		));
	}

	public function testRedactorClearsAuthorshipForOneUserOnly(): void
	{
		$target = $this->insertTarget(self::SITE_A);
		$this->insertRevision(self::SITE_A, $target, 1, 'publish', $this->currentQuarter(), 777001, 'Gone User');
		$this->insertRevision(self::SITE_A, $target, 2, 'publish', $this->currentQuarter(), 777002, 'Other User');

		$redactor = new RevisionAuthorRedactor($this->connection, new DatabaseTableNameResolver($this->connection, self::SCHEMA));
		self::assertSame(1, $redactor->redact(777001));

		$labels = $this->connection->fetchFirstColumn(sprintf('SELECT author_label FROM %s.content_revisions WHERE target_id = :id ORDER BY revision_number', self::SCHEMA), ['id' => $target]);
		self::assertSame([null, 'Other User'], $labels);
	}

	public function testRemovingAUserRedactsTheirRevisionsThroughTheDoctrineListener(): void
	{
		$now = new \DateTimeImmutable();
		$user = new User();
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate($now);
		$user->setProperties(new ArrayCollection());
		$user->setProperty('username', 'revision-author-'.bin2hex(random_bytes(4)));
		$this->entityManager->persist($user);
		$this->entityManager->flush();

		$target = $this->insertTarget(self::SITE_A);
		$this->insertRevision(self::SITE_A, $target, 1, 'publish', $this->currentQuarter(), (int) $user->getId(), 'Departing');

		$this->entityManager->remove($user);
		$this->entityManager->flush();

		self::assertNull($this->connection->fetchOne(sprintf('SELECT author_id FROM %s.content_revisions WHERE target_id = :id', self::SCHEMA), ['id' => $target]));
	}

	public function testOrmPersistsRevisionsAndAssignsGeneratedIds(): void
	{
		$target = $this->insertTarget(self::SITE_A);
		$revision = new ContentRevision(
			self::SITE_A,
			'template',
			$target,
			1,
			RevisionKind::Checkpoint,
			RevisionState::Draft,
			new RevisionSnapshot(['main' => []], ['title' => 'T']),
			null,
			null,
			'  first  ',
			['restored_from_revision' => null],
			new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
		);

		$this->entityManager->persist($revision);
		$this->entityManager->flush();
		$this->entityManager->clear();

		self::assertGreaterThan(0, (int) $revision->getId());
		$loaded = $this->entityManager->getRepository(ContentRevision::class)->findOneByNumber(self::SITE_A, 'template', $target, 1);
		self::assertInstanceOf(ContentRevision::class, $loaded);
		self::assertSame('first', $loaded->getChangeNote());
		self::assertSame(['title' => 'T'], $loaded->getSnapshot()->settings);
		self::assertSame($revision->getContentHash(), $loaded->getContentHash());
	}

	private function insertTarget(int $siteId): int
	{
		return (int) $this->connection->fetchOne(
			sprintf("INSERT INTO %s.object_lookup (created_date, creator_id, site_id, type) VALUES (NOW(), 0, :site, 'template') RETURNING id", self::SCHEMA),
			['site' => $siteId],
		);
	}

	private function insertRevision(int $siteId, int $targetId, int $number, string $kind, \DateTimeImmutable $createdDate, ?int $authorId = null, ?string $authorLabel = null): void
	{
		$this->connection->executeStatement(
			sprintf(
				"INSERT INTO %s.content_revisions (site_id, created_date, target_type, target_id, revision_number, kind, state, blocks, settings, content_hash, author_id, author_label) VALUES (:site, :created, 'template', :target, :number, :kind, 'draft', '{}'::jsonb, '{}'::jsonb, :hash, :author, :label)",
				self::SCHEMA,
			),
			[
				'site' => $siteId,
				'created' => $createdDate->format('Y-m-d H:i:s'),
				'target' => $targetId,
				'number' => $number,
				'kind' => $kind,
				'hash' => str_repeat('a', 64),
				'author' => $authorId,
				'label' => $authorLabel,
			],
		);
	}

	private function countRevisions(int $targetId): int
	{
		return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s.content_revisions WHERE target_id = :id', self::SCHEMA), ['id' => $targetId]);
	}

	/** Runs a statement that must fail, rolling back to a savepoint so the surrounding transaction survives. */
	private function assertRejected(callable $statement): void
	{
		$name = 'expected_failure_'.(++$this->savepoint);
		$this->connection->executeStatement('SAVEPOINT '.$name);
		try {
			$statement();
			self::fail('The database accepted a statement that should have been rejected.');
		} catch (DbalException $exception) {
			self::assertMatchesRegularExpression('/immutable|does not match/i', $exception->getMessage());
		} finally {
			$this->connection->executeStatement('ROLLBACK TO SAVEPOINT '.$name);
		}
	}

	private function currentQuarter(): \DateTimeImmutable
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$month = intdiv((int) $now->format('n') - 1, 3) * 3 + 1;

		return $now->setDate((int) $now->format('Y'), $month, 1)->setTime(0, 0)->modify('+2 days');
	}

	private function nextQuarter(): \DateTimeImmutable
	{
		return $this->currentQuarter()->modify('+3 months');
	}
}
