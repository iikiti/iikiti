<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\GuestApiUser;
use iikiti\CMS\Security\UserAccountChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class UserAccountCheckerTest extends TestCase
{
	public function testCheckPreAuthDoesNotThrowForDeactivatedUser(): void
	{
		$user = new User();
		$user->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);

		$checker = new UserAccountChecker();
		$checker->checkPreAuth($user);

		self::assertFalse($user->isActive());
	}

	public function testCheckPostAuthAllowsActiveUser(): void
	{
		$user = new User();
		$checker = new UserAccountChecker();
		$checker->checkPostAuth($user);

		self::assertTrue($user->isActive());
	}

	public function testCheckPostAuthBlocksDeactivatedUser(): void
	{
		$user = new User();
		$user->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);

		$checker = new UserAccountChecker();
		$this->expectException(CustomUserMessageAccountStatusException::class);
		$checker->checkPostAuth($user);
	}

	public function testCheckPostAuthIgnoresNonCmsUserPrincipals(): void
	{
		$guest = new GuestApiUser('example.test', 'site-1');
		$checker = new UserAccountChecker();
		$checker->checkPostAuth($guest);

		self::assertSame('example.test', $guest->getSiteHost());
	}
}
