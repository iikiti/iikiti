<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Revision;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\Diff\BlockTreeDiffer;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionManager;
use iikiti\CMS\Content\Revision\RevisionNumberAllocator;
use iikiti\CMS\Content\Revision\RevisionPreviewRenderer;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Content\Revision\Target\TemplateRevisionTarget;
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
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\PlainCssCompiler;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class RevisionManagerTest extends TestCase
{
	/** @var array<int,ContentRevision> */
	private array $stored = [];
	private int $counter = 0;

	protected function setUp(): void
	{
		$this->stored = [];
		$this->counter = 0;
	}

	public function testCreateCheckpointRestoreScopesConflictAndEpochBump(): void
	{
		$template = $this->template(10, 2, ['main' => [['id' => 'b1', 'type' => 'text']]], ['title' => 'V1']);
		$manager = $this->manager($template, canWrite: true, canPublish: true);
		$user = $this->user(3);

		$cp = $manager->createCheckpoint('template', 10, $user, 'before edit');
		self::assertTrue($cp['created']);
		self::assertSame(2, $cp['revision']['revisionNumber']);

		// Mutate draft blocks & settings directly to simulate later edits.
		$template->setProperty('blocks_draft', ['main' => [['id' => 'b2', 'type' => 'text']]]);
		$template->setProperty('settings_draft', ['title' => 'V2']);
		$template->setProperty('draft_version', 5);
		$template->setProperty('settings_version', 3);

		// Stale ifMatch must fail with conflict.
		$conflict = $manager->restore('template', 10, 1, $user, RestoreScope::Blocks, 'revert', false, ['blocks' => 4]);
		self::assertFalse($conflict['ok']);
		self::assertTrue($conflict['conflict']);

		// Restore blocks ONLY: settings_draft stays 'V2'.
		$blocksOnly = $manager->restore('template', 10, 1, $user, RestoreScope::Blocks, 'revert blocks', false, ['blocks' => 5]);
		self::assertTrue($blocksOnly['ok']);
		self::assertSame(1, $blocksOnly['epoch']);
		self::assertSame(['main' => [['id' => 'b1', 'type' => 'text']]], $template->getProperties()->get('blocks_draft')?->getValue());
		self::assertSame(['title' => 'V2'], $template->getProperties()->get('settings_draft')?->getValue());

		// Restore settings & publish: settings becomes 'V1', published & draft match, epoch becomes 2.
		$andPublish = $manager->restore('template', 10, 1, $user, RestoreScope::Settings, 'revert settings', true, ['settings' => 3]);
		self::assertTrue($andPublish['ok']);
		self::assertTrue($andPublish['published']);
		self::assertSame(2, $andPublish['epoch']);
		self::assertSame(['title' => 'V1'], $template->getProperties()->get('settings')?->getValue());
		self::assertNull($template->getProperties()->get('settings_draft'));
	}

	public function testRestoreWithPublishRequiresPublishPermission(): void
	{
		$template = $this->template(10, 2, ['main' => []], ['title' => 'V1']);
		$manager = $this->manager($template, canWrite: true, canPublish: false);

		$this->expectException(AccessDeniedHttpException::class);
		$manager->restore('template', 10, 1, $this->user(1), RestoreScope::Both, null, true);
	}

	public function testCrossSiteTargetIsHiddenWith404WhileGlobalTemplateIsAllowed(): void
	{
		$siteTwoTemplate = $this->template(10, 2, ['main' => []], []);
		$manager = $this->manager($siteTwoTemplate, canWrite: true, canPublish: false);

		$this->expectException(NotFoundHttpException::class);
		$manager->list('template', 10, $this->user(1), scopedSiteId: 1);
	}

	public function testGlobalTemplateIsAccessibleFromAnySite(): void
	{
		$globalTemplate = $this->template(10, 0, ['main' => []], ['title' => 'Global']);
		$manager = $this->manager($globalTemplate, canWrite: true, canPublish: false);
		$cp = $manager->createCheckpoint('template', 10, $this->user(1), 'global cp', scopedSiteId: 99);

		self::assertTrue($cp['created']);
		$diff = $manager->diff('template', 10, 1, 'draft', $this->user(1), scopedSiteId: 99);
		self::assertSame([], $diff['diff']['blocks']);
	}

	public function testPreviewRendererProducesSandboxedHtmlWithoutScriptTags(): void
	{
		$twig = new Environment(new ArrayLoader(['blocks/text.html.twig' => '<p>{{ content.text|default("") }}</p>']));
		$renderer = new BlockRenderer(
			new BlockTypeRegistry([]),
			$twig,
			new QueryExecutor([]),
			new QueryFieldCatalog(self::createStub(EntityManagerInterface::class)),
			new PlainCssCompiler(),
		);
		$preview = new RevisionPreviewRenderer($renderer);

		$html = $preview->render(new RevisionSnapshot(['main' => [['id' => 'b1', 'type' => 'text', 'content' => ['text' => 'Hello']]]], []), 'template');
		self::assertStringContainsString("default-src 'none'", $html);
		self::assertStringContainsString('data-region="main"', $html);

		$settingsHtml = $preview->render(new RevisionSnapshot(null, ['key' => '<script>alert(1)</script>']), 'site_home');
		self::assertStringNotContainsString('<script>alert(1)</script>', $settingsHtml);
		self::assertStringContainsString('&lt;script&gt;', $settingsHtml);
	}

	/**
	 * @param array<string,mixed> $blocks
	 * @param array<string,mixed> $settings
	 */
	private function template(int $id, int $siteId, array $blocks, array $settings): Template
	{
		$t = new Template();
		(new \ReflectionProperty(DbObject::class, 'properties'))->setValue($t, new ArrayCollection());
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($t, $id);
		$t->setSiteId($siteId);
		$t->setProperty('blocks_draft', $blocks);
		$t->setProperty('settings_draft', $settings);
		$t->setProperty(RoomChannel::EPOCH_PROPERTY, 0);

		return $t;
	}

	private function user(int $id): User
	{
		$user = self::createStub(User::class);
		$user->method('getId')->willReturn($id);
		$user->method('getUsername')->willReturn('editor-'.$id);

		return $user;
	}

	private function manager(Template $template, bool $canWrite, bool $canPublish): RevisionManager
	{
		$connection = self::createStub(Connection::class);
		$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $n): string => '"'.$n.'"');
		$connection->method('quote')->willReturnCallback(static fn (string $v): string => "'".$v."'");
		$connection->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []) use ($template): mixed {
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
		$revRepo->method('findOneByNumber')->willReturnCallback(fn ($s, $t, $id, int $num): ?ContentRevision => $this->stored[$num] ?? null);
		$revRepo->method('findLatest')->willReturnCallback(fn (): ?ContentRevision => [] === $this->stored ? null : $this->stored[array_key_last($this->stored)]);
		$revRepo->method('findLatestByState')->willReturnCallback(function ($s, $t, $id, RevisionState $state): ?ContentRevision {
			$filtered = array_values(array_filter($this->stored, static fn (ContentRevision $r): bool => $r->getState() === $state));

			return [] === $filtered ? null : $filtered[array_key_last($filtered)];
		});

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);
		$em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn): mixed => $fn($em));
		$em->method('getRepository')->willReturn($tplRepo);
		$em->method('persist')->willReturnCallback(function (object $e): void {
			if ($e instanceof ContentRevision) {
				$this->stored[$e->getRevisionNumber()] = $e;
			}
		});
		$em->method('find')->willReturn(null);

		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturnCallback(
			static fn (User $u, string $obj, string $action): bool => 'publish' === $action ? $canPublish : $canWrite,
		);
		$roleHierarchy = self::createStub(\Symfony\Component\Security\Core\Role\RoleHierarchyInterface::class);
		$roleHierarchy->method('getReachableRoleNames')->willReturn(['ROLE_SUPER_ADMIN']);
		$siteAccess = new \iikiti\CMS\Security\SiteAccessPolicy(self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class), $roleHierarchy);
		$policy = new ContentAccessPolicy($checker, $siteAccess);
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

		$renderer = new BlockRenderer(
			new BlockTypeRegistry([]),
			new Environment(new ArrayLoader([])),
			new QueryExecutor([]),
			new QueryFieldCatalog(self::createStub(EntityManagerInterface::class)),
			new PlainCssCompiler(),
		);

		return new RevisionManager(
			$em,
			$lock,
			$targets,
			$recorder,
			$revRepo,
			new BlockTreeDiffer(),
			new RevisionPreviewRenderer($renderer),
			new PresenceStore($pool),
		);
	}
}
