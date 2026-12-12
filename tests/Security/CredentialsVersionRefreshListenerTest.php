<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Event\Subscriber\UserSiteContextSubscriber;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\CredentialsVersionRefreshListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

final class CredentialsVersionRefreshListenerTest extends TestCase
{
	public function testMarksChangedWhenRefreshedUserIsDeactivated(): void
	{
		$original = $this->makeUser('alice');
		$refreshed = $this->makeUser('alice');
		$refreshed->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);

		$token = new UsernamePasswordToken($original, 'main', ['ROLE_USER']);
		$event = new CheckRefreshedUserEvent($token, $original, $refreshed, false);

		new CredentialsVersionRefreshListener()->onCheckRefreshedUser($event);

		self::assertTrue($event->isUserChanged());
		self::assertInstanceOf(CustomUserMessageAccountStatusException::class, $event->getException());
	}

	public function testMarksChangedWhenCredentialsVersionDiffers(): void
	{
		$original = $this->makeUser('alice');
		$refreshed = $this->makeUser('alice');
		$refreshed->incrementCredentialsVersion();

		$token = new UsernamePasswordToken($original, 'main', ['ROLE_USER']);
		$event = new CheckRefreshedUserEvent($token, $original, $refreshed, false);

		new CredentialsVersionRefreshListener()->onCheckRefreshedUser($event);

		self::assertTrue($event->isUserChanged());
	}

	public function testNeverClearsExistingUserChangedFlagOnRoleDemotion(): void
	{
		$original = $this->makeUser('alice');
		$refreshed = $this->makeUser('alice');

		$token = new UsernamePasswordToken($original, 'main', ['ROLE_ADMIN']);
		$event = new CheckRefreshedUserEvent($token, $original, $refreshed, true);

		new CredentialsVersionRefreshListener()->onCheckRefreshedUser($event);

		self::assertTrue($event->isUserChanged());
	}

	public function testUserSiteContextSubscriberDoesNotRescueDeactivatedOrRevokedUser(): void
	{
		$site = new Site();
		$ref = new \ReflectionProperty(\iikiti\CMS\Entity\DbObject::class, 'id');
		$ref->setValue($site, 5);

		$original = $this->makeUser('alice');
		$original->setCurrentSite($site);

		$refreshed = $this->makeUser('alice');
		$refreshed->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);
		$refreshed->incrementCredentialsVersion();

		$token = new UsernamePasswordToken($original, 'main', ['ROLE_USER']);
		$event = new CheckRefreshedUserEvent($token, $original, $refreshed, true);

		$subscriber = new UserSiteContextSubscriber(self::createStub(SiteRegistry::class));
		$subscriber->onCheckRefreshedUser($event);

		self::assertTrue($event->isUserChanged());
	}

	private function makeUser(string $username): User
	{
		$user = new User();
		$prop = new ObjectProperty();
		$prop->setName('username');
		$prop->setValue($username);
		$prop->setObject($user);
		$user->getProperties()->set('username', $prop);

		return $user;
	}
}
