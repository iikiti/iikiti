<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\SearchReplace;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionNumberAllocator;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Content\Revision\Target\TemplateRevisionTarget;
use iikiti\CMS\Content\SearchReplace\SearchReplaceCandidateFinder;
use iikiti\CMS\Content\SearchReplace\SearchReplacePreviewStore;
use iikiti\CMS\Content\SearchReplace\SearchReplaceService;
use iikiti\CMS\Content\SearchReplace\SearchReplaceTargetApplier;
use iikiti\CMS\Content\SearchReplace\TextMatcher;
use iikiti\CMS\Content\SearchReplace\TextValueWalker;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\SitePartitionManager;
use iikiti\CMS\Entity\ContentRevision;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ContentRevisionRepository;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SearchReplaceServiceTest extends TestCase
{
	/** @var array<int,ContentRevision> */
	private array $revisions = [];
	private int $counter = 0;

	protected function setUp(): void
	{
		$this->revisions = [];
		$this->counter = 0;
	}

	public function testPreviewAndApplyCreatesNewRevisionAndSkipsStaleTarget(): void
	{
		$template = $this->template(10, 1, 'Alpha one, Alpha two');
		$service = $this->service($template);
		$user = $this->user(5);

		$preview = $service->preview($user, 1, 'Alpha', targetType: 'template', targetId: 10);
		self::assertSame(2, $preview['totalMatches']);
		$firstMatchId = $preview['matches'][0]['matchId'];

		// Preview belongs to user 5 on site 1 only.
		try {
			$service->apply($this->user(99), 1, $preview['previewId'], [$firstMatchId], 'Beta');
			self::fail('Another user must not be able to use this preview.');
		} catch (NotFoundHttpException) {
			$this->addToAssertionCount(1);
		}

		// Apply only the first match.
		$applied = $service->apply($user, 1, $preview['previewId'], [$firstMatchId], 'Beta', 'fix first', false);
		self::assertSame('completed', $applied['status']);
		self::assertSame(1, $applied['updatedTargets']);
		self::assertSame(1, $applied['replacedCount']);
		self::assertSame('Beta one, Alpha two', $template->getProperties()->get('blocks_draft')?->getValue()['main'][0]['content']['text']);
		self::assertSame(1, $template->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue());
		$kinds = array_map(static fn (ContentRevision $r): RevisionKind => $r->getKind(), $this->revisions);
		self::assertContains(RevisionKind::Replace, $kinds);

		// Re-applying with the old preview must skip the target as stale because the draft changed.
		$stale = $service->apply($user, 1, $preview['previewId'], 'all', 'Gamma');
		self::assertSame(0, $stale['updatedTargets']);
		self::assertSame(1, $stale['staleTargets']);
	}

	private function template(int $id, int $siteId, string $text): Template
	{
		$t = new Template();
		(new \ReflectionProperty(DbObject::class, 'properties'))->setValue($t, new ArrayCollection());
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($t, $id);
		$t->setSiteId($siteId);
		$t->setProperty('blocks_draft', [
			'main' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => $text]]],
		]);
		$t->setProperty('settings_draft', []);
		$t->setProperty(RoomChannel::EPOCH_PROPERTY, 0);

		return $t;
	}

	private function user(int $id): User
	{
		$user = self::createStub(User::class);
		$user->method('getId')->willReturn($id);
		$user->method('getUsername')->willReturn('user-'.$id);

		return $user;
	}

	private function service(Template $template): SearchReplaceService
	{
		$connection = self::createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $n): string => '"'.$n.'"');
		$connection->method('quote')->willReturnCallback(static fn (string $v): string => "'".$v."'");
		$connection->method('fetchOne')->willReturnCallback(function (string $sql) use ($template): mixed {
			if (str_contains($sql, 'object_identity')) {
				return $template->getSiteId();
			}
			if (str_contains($sql, 'content_revision_heads')) {
				return ++$this->counter;
			}

			return true;
		});
		$names = new DatabaseTableNameResolver($connection);

		$tplRepo = self::createStub(TemplateRepository::class);
		$tplRepo->method('find')->willReturn($template);

		$revRepo = self::createStub(ContentRevisionRepository::class);
		$revRepo->method('findLatest')->willReturnCallback(fn (): ?ContentRevision => [] === $this->revisions ? null : $this->revisions[array_key_last($this->revisions)]);
		$revRepo->method('findLatestByState')->willReturnCallback(function ($s, $t, $id, RevisionState $state): ?ContentRevision {
			$filtered = array_values(array_filter($this->revisions, static fn (ContentRevision $r): bool => $r->getState() === $state));

			return [] === $filtered ? null : $filtered[array_key_last($filtered)];
		});

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn): mixed => $fn($em));
		$em->method('getRepository')->willReturn($tplRepo);
		$em->method('persist')->willReturnCallback(function (object $e): void {
			if ($e instanceof ContentRevision) {
				$this->revisions[$e->getRevisionNumber()] = $e;
			}
		});
		$em->method('find')->willReturn(null);

		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturn(true);
		$policy = new ContentAccessPolicy($checker);
		$targets = new RevisionTargetRegistry([new TemplateRevisionTarget($em, $policy)]);
		$lock = new ContentTargetLock($em, $targets, new SitePartitionManager($connection, $names), $names);
		$recorder = new RevisionRecorder($em, new RevisionNumberAllocator($connection, $names), $revRepo, 600);

		$poolValues = [];
		$pool = self::createStub(CacheItemPoolInterface::class);
		$pool->method('getItem')->willReturnCallback(function (string $k) use (&$poolValues): CacheItemInterface {
			return new class($k, $poolValues) implements CacheItemInterface {
				/** @param array<string,mixed> $v */
				public function __construct(private readonly string $k, private array &$v)
				{
				}

				public function getKey(): string
				{
					return $this->k;
				}

				public function get(): mixed
				{
					return $this->v[$this->k] ?? null;
				}

				public function isHit(): bool
				{
					return array_key_exists($this->k, $this->v);
				}

				public function set(mixed $val): static
				{
					$this->v[$this->k] = $val;

					return $this;
				}

				public function expiresAt(?\DateTimeInterface $e): static
				{
					return $this;
				}

				public function expiresAfter(\DateInterval|int|null $t): static
				{
					return $this;
				}
			};
		});
		$pool->method('save')->willReturn(true);

		$matcher = new TextMatcher();
		$walker = new TextValueWalker(new BlockTypeRegistry([new CoreBlockTypeProvider()]), $matcher);

		return new SearchReplaceService(
			$targets,
			$matcher,
			$walker,
			new SearchReplaceCandidateFinder($connection, $names, $matcher),
			new SearchReplacePreviewStore($pool),
			new SearchReplaceTargetApplier($em, $lock, $recorder, $matcher, $walker, new PresenceStore($pool)),
			null,
		);
	}
}
