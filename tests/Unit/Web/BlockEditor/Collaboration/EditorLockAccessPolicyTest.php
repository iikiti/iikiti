<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor\Collaboration;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockAccessPolicy;
use PHPUnit\Framework\TestCase;

final class EditorLockAccessPolicyTest extends TestCase
{
	public function testSameUserCanTakeoverOwnLockWithoutPublishPermission(): void
	{
		$permissionChecker = self::createStub(PermissionChecker::class);
		$permissionChecker->method('canAccess')->willReturn(false);

		$policy = new EditorLockAccessPolicy($permissionChecker);
		$user = $this->makeUser(42);
		$template = $this->makeTemplate(1);

		self::assertTrue($policy->canTakeover($user, 'template', $template, 42));
		self::assertFalse($policy->canForceTakeover($user, 'template', $template));
		self::assertFalse($policy->canTakeover($user, 'template', $template, 99));
	}

	public function testPublisherCanForceTakeoverAnotherUsersLock(): void
	{
		$permissionChecker = self::createStub(PermissionChecker::class);
		$permissionChecker->method('canAccess')->willReturnCallback(
			static fn (User $u, string $type, string $action): bool => 'Template' === $type && 'publish' === $action,
		);

		$policy = new EditorLockAccessPolicy($permissionChecker);
		$user = $this->makeUser(42);
		$template = $this->makeTemplate(1);

		self::assertTrue($policy->canForceTakeover($user, 'template', $template));
		self::assertTrue($policy->canTakeover($user, 'template', $template, 99));
	}

	private function makeUser(int $id): User
	{
		$user = new User();
		$user->setProperties(new ArrayCollection());
		$ref = new \ReflectionProperty($user, 'id');
		$ref->setValue($user, $id);

		return $user;
	}

	private function makeTemplate(int $siteId): Template
	{
		$template = new Template();
		$template->setProperties(new ArrayCollection());
		$template->setSiteId($siteId);

		return $template;
	}
}
