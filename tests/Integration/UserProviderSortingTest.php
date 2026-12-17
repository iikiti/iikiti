<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use ApiPlatform\Metadata\GetCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\UserResource;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\State\Provider\UserProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class UserProviderSortingTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	/** @var list<User> */
	private array $createdUsers = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getContainer()->get(EntityManagerInterface::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->createdUsers as $user) {
			$managed = $this->em->find(User::class, $user->getId());
			if (null !== $managed) {
				$this->em->remove($managed);
			}
		}
		$this->em->flush();
		parent::tearDown();
	}

	public function testSortsByLastLoginAtNullsLastAndUsername(): void
	{
		$u1 = $this->createUser('zz_sort_test_a', new \DateTimeImmutable('2026-12-10T10:00:00Z'));
		$u2 = $this->createUser('zz_sort_test_b', new \DateTimeImmutable('2026-12-16T10:00:00Z'));
		$u3 = $this->createUser('zz_sort_test_c', null);

		$admin = new User();
		$rolesProp = new ObjectProperty();
		$rolesProp->setName('roles');
		$rolesProp->setValue([0 => ['ROLE_SUPER_ADMIN']]);
		$rolesProp->setObject($admin);
		$admin->getProperties()->set('roles', $rolesProp);
		$security = $this->createStub(Security::class);
		$security->method('getUser')->willReturn($admin);

		$policy = self::getContainer()->get(SiteAccessPolicy::class);

		$provider = new UserProvider(
			userRepository: self::getContainer()->get(UserRepository::class),
			pageSize: 100,
			security: $security,
			siteAccessPolicy: $policy,
			entityManager: $this->em,
			tableNames: self::getContainer()->get(DatabaseTableNameResolver::class),
		);

		$paginator = $provider->provide(new GetCollection(), [], [
			'filters' => ['page' => 1, 'itemsPerPage' => 100, 'sort' => 'lastLoginAt:desc,username:asc'],
		]);

		/** @var list<UserResource> $all */
		$all = iterator_to_array($paginator);
		$ours = array_values(array_filter(
			$all,
			static fn (UserResource $r): bool => is_string($r->username) && str_starts_with($r->username, 'zz_sort_test_'),
		));

		self::assertCount(3, $ours);
		self::assertSame('zz_sort_test_b', $ours[0]->username);
		self::assertSame('zz_sort_test_a', $ours[1]->username);
		self::assertSame('zz_sort_test_c', $ours[2]->username);
		self::assertNotNull($ours[0]->lastLoginAt);
		self::assertNull($ours[2]->lastLoginAt);
	}

	private function createUser(string $username, ?\DateTimeImmutable $lastLogin): User
	{
		$user = new User();
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setCreatorId(1);
		$prop = new ObjectProperty();
		$prop->setName('username');
		$prop->setValue($username);
		$prop->setObject($user);
		$user->getProperties()->set('username', $prop);

		if (null !== $lastLogin) {
			$user->setLastLoginAt($lastLogin);
		}

		$this->em->persist($user);
		$this->em->flush();
		$this->createdUsers[] = $user;

		return $user;
	}
}
