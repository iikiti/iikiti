<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EditorLockingIntegrationTest extends KernelTestCase
{
	private EditorLockManager $lockManager;
	private Connection $connection;
	private DatabaseTableNameResolver $tableNames;
	private string $testLockKey;

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$connection = $container->get(Connection::class);
		$tableNames = $container->get(DatabaseTableNameResolver::class);
		$lockManager = $container->get(EditorLockManager::class);
		self::assertInstanceOf(Connection::class, $connection);
		self::assertInstanceOf(DatabaseTableNameResolver::class, $tableNames);
		self::assertInstanceOf(EditorLockManager::class, $lockManager);
		$this->connection = $connection;
		$this->tableNames = $tableNames;
		$this->lockManager = $lockManager;
		$this->testLockKey = EditorLockKey::for(999, 'template', 999999, null);

		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE site_id = 999', $this->tableNames->resolve('editor_locks')),
		);
	}

	protected function tearDown(): void
	{
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE site_id = 999', $this->tableNames->resolve('editor_locks')),
		);
		parent::tearDown();
	}

	public function testAtomicAcquireRenewContentionTakeoverAndRelease(): void
	{
		$userA = $this->makeUser(101);
		$userB = $this->makeUser(202);
		$context = ['contextType' => 'template', 'contextId' => 999999, 'siteId' => 999, 'contentLocale' => null];

		// 1. User A acquires lock
		$acqA = $this->lockManager->acquireOrRenew($this->testLockKey, $context, $userA, 'Alice', 'tab-a1');
		self::assertTrue($acqA->isAcquired());
		self::assertSame('1', $acqA->lockToken);
		self::assertArrayNotHasKey('tabId', $acqA->holder ?? []);

		// 2. Same user & same tab renews without bumping fencing_token
		$renewA = $this->lockManager->acquireOrRenew($this->testLockKey, $context, $userA, 'Alice', 'tab-a1');
		self::assertTrue($renewA->isAcquired());
		self::assertSame('1', $renewA->lockToken);

		// 3. Same user in a second tab sees locked_by_self_other_tab
		$tabA2 = $this->lockManager->acquireOrRenew($this->testLockKey, $context, $userA, 'Alice', 'tab-a2');
		self::assertFalse($tabA2->isAcquired());
		self::assertSame('locked_by_self_other_tab', $tabA2->status);
		self::assertNull($tabA2->lockToken);

		// 4. User B sees locked_by_other
		$acqB = $this->lockManager->acquireOrRenew($this->testLockKey, $context, $userB, 'Bob', 'tab-b1');
		self::assertFalse($acqB->isAcquired());
		self::assertSame('locked_by_other', $acqB->status);
		self::assertNull($acqB->lockToken);

		// 5. Write validation passes for User A (tab-a1 + token 1) and fails for User B or missing tabId
		self::assertTrue($this->lockManager->validateWriteAccess($this->testLockKey, 101, 'tab-a1', '1')->allowed);
		self::assertFalse($this->lockManager->validateWriteAccess($this->testLockKey, 101, '', '1')->allowed);
		self::assertFalse($this->lockManager->validateWriteAccess($this->testLockKey, 202, 'tab-b1', '1')->allowed);

		// 6. Self-takeover TOCTOU guard: User B cannot use expectedHolderUserId=202 to steal User A's lock
		$blockedSelfTakeover = $this->lockManager->takeover($this->testLockKey, $context, $userB, 'Bob', 'tab-b1', expectedHolderUserId: 202);
		self::assertFalse($blockedSelfTakeover->isAcquired());
		self::assertSame('contested', $blockedSelfTakeover->status);

		// 7. Authorized force takeover by User B increments fencing_token and invalidates User A's token
		$takeoverB = $this->lockManager->takeover($this->testLockKey, $context, $userB, 'Bob', 'tab-b1');
		self::assertTrue($takeoverB->isAcquired());
		self::assertSame('2', $takeoverB->lockToken);
		self::assertFalse($this->lockManager->validateWriteAccess($this->testLockKey, 101, 'tab-a1', '1')->allowed);
		self::assertTrue($this->lockManager->validateWriteAccess($this->testLockKey, 202, 'tab-b1', '2')->allowed);

		// 8. Cross-locale conflict detection finds User B's active lock for User A
		self::assertNotNull($this->lockManager->findActiveLockByOtherForTarget(999, 'template', 999999, 101, 'tab-a1'));
		self::assertNull($this->lockManager->findActiveLockByOtherForTarget(999, 'template', 999999, 202, 'tab-b1'));

		// 9. Release by User B clears lock
		self::assertTrue($this->lockManager->release($this->testLockKey, 202, 'tab-b1'));
		self::assertFalse($this->lockManager->validateWriteAccess($this->testLockKey, 202, 'tab-b1', '2')->allowed);
	}

	private function makeUser(int $id): User
	{
		$user = new User();
		$user->setProperties(new ArrayCollection());
		$ref = new \ReflectionProperty($user, 'id');
		$ref->setValue($user, $id);

		return $user;
	}
}
